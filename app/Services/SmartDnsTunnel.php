<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\TunnelController;
use App\Models\{ManagedServer, ServerTunnel, SmartDnsInstance};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SmartDnsTunnel
{
    public function __construct(private readonly TunnelManager $manager)
    {
    }

    public function provision(ManagedServer $iran, ManagedServer $foreign, string $address, int $publicPort, string $name): array
    {
        $iranPorts = $this->manager->reservedPorts($iran, includeForwardTargets: false);
        abort_if(in_array(53, $iranPorts, true) || in_array($publicPort, $iranPorts, true), 422,
            'پورت DNS یا HTTPS ورودی در سرور ایران رزرو شده است.');
        // Forward targets may be shared by multiple ingress servers. Only local listeners conflict with Smart DNS.
        $foreignPorts = $this->manager->reservedPorts($foreign, includeForwardTargets: false);
        abort_if(in_array(53, $foreignPorts, true) || in_array($publicPort, $foreignPorts, true),
            422, 'پورت DNS یا HTTPS خروجی در سرور خارج رزرو شده است.');
        $tunnels = ServerTunnel::where('iran_server_id', $iran->id)->where('foreign_server_id', $foreign->id)
            ->where('kind', 'reverse')->where('transport', 'tcp')->where('orientation', 'normal')
            ->whereIn('status', ['connected', 'checking', 'degraded', 'queued'])->orderBy('id')->get();
        foreach ($tunnels as $tunnel) {
            $settings = $tunnel->settings;
            if ($tunnel->engine !== 'backpack' || !($settings['enabled'] ?? true)
                || ($settings['connection_mode'] ?? 'direct') !== 'direct'
                || ($settings['port_protocol'] ?? 'tcp') === 'udp') continue;
            $apply = $tunnel->operations()->whereIn('action', ['apply', 'reconfigure'])->latest('id')->first();
            $firstApplyPending = $tunnel->status === 'queued' && $apply?->action === 'apply'
                && in_array($apply->status, ['queued', 'running'], true) && !$apply->deadline->isPast();
            if (!$firstApplyPending && ($tunnel->status === 'queued' || ($apply && $apply->status !== 'succeeded'))) continue;
            $port = $this->mappingPorts($tunnel, $publicPort)[0] ?? null;
            if ($port) return ['id' => $tunnel->id, 'owned' => false, 'port' => $port];
        }

        $port = $this->port([...$iranPorts, ...$foreignPorts, $publicPort]);
        $carrier = $this->port([...$iranPorts, ...$foreignPorts, $publicPort, $port]);
        $request = Request::create('/', 'POST', [
            'name' => mb_substr('Smart DNS · '.$name, 0, 100), 'creation_mode' => 'manual',
            'iran_server_id' => $iran->id, 'foreign_server_id' => $foreign->id,
            'kind' => 'reverse', 'transport' => 'tcp', 'orientation' => 'normal',
            'public_host' => $address, 'tunnel_port' => $carrier,
            'accept_udp' => false, 'preserve_client_ip' => false,
            'mappings' => [['public_port' => $port, 'target_port' => $publicPort]],
        ]);
        $result = app(TunnelController::class)->store($request, $this->manager)->getData(true);
        return ['id' => (int) $result['data']['id'], 'owned' => true, 'port' => $port];
    }

    private function port(array $blocked): int
    {
        for ($i = 0; $i < 100; $i++) {
            $port = random_int(12000, 19999);
            if (!in_array($port, $blocked, true)) return $port;
        }
        abort(409, 'پورت آزاد برای تونل Smart DNS پیدا نشد.');
    }

    public function ready(array $route, SmartDnsInstance $instance): bool
    {
        $tunnel = ServerTunnel::find($route['id']);
        $apply = $tunnel?->operations()->whereIn('action', ['apply', 'reconfigure'])->latest('id')->first();
        if (in_array($apply?->status, ['queued', 'running'], true) && !$apply->deadline->isPast()) return false;
        if (!$tunnel || in_array($tunnel->status, ['deleted', 'stopped'], true) || ($apply && $apply->status !== 'succeeded')
            || !($tunnel->settings['enabled'] ?? true)
            || (int) $tunnel->foreign_server_id !== (int) $instance->managed_server_id
            || (int) $tunnel->iran_server_id !== (int) $instance->ingress?->managed_server_id) {
            throw new \DomainException('تونل Smart DNS آماده نشد. اتصال دو سرور و پورت‌ها را بررسی کنید و همگام‌سازی را دوباره بزنید.');
        }
        if (in_array((int) $route['port'], $this->mappingPorts($tunnel, (int) $instance->doh_port), true)) return true;
        throw new \DomainException('نگاشت پورت HTTPS برای این سرویس در تونل پیدا نشد.');
    }

    public function proxyMapping(SmartDnsInstance $origin, SmartDnsInstance $ingress): ?array
    {
        $configuration = $origin->configuration ?? [];
        $route = $configuration['managed_tunnel'] ?? null;
        $port = (int) ($route['port'] ?? 0);
        if (!$route || ($configuration['relay_address'] ?? null) !== '127.0.0.1'
                || $port < 1 || $port > 65535 || (int) ($configuration['relay_port'] ?? 0) !== $port || !$origin->doh_host) return null;
        $tunnel = ServerTunnel::find($route['id']);
        if (!$tunnel || $tunnel->status === 'deleted' || $tunnel->engine !== 'backpack' || $tunnel->kind !== 'reverse'
                || $tunnel->transport !== 'tcp' || $tunnel->orientation !== 'normal'
                || ($tunnel->settings['connection_mode'] ?? 'direct') !== 'direct'
                || (int) $tunnel->iran_server_id !== (int) $ingress->managed_server_id
                || (int) $tunnel->foreign_server_id !== (int) $origin->managed_server_id
                || !in_array($port, $this->mappingPorts($tunnel, (int) $origin->doh_port), true)) return null;
        return ['id' => (int) $tunnel->id, 'port' => $port];
    }

    private function mappingPorts(ServerTunnel $tunnel, int $targetPort): array
    {
        if (($tunnel->settings['port_protocol'] ?? 'tcp') === 'udp') return [];
        $ports = [];
        foreach ($tunnel->settings['mappings'] ?? [] as $map) {
            $port = (int) $map['public_port'];
            if ((int) $map['target_port'] === $targetPort && !in_array($port, [53, $targetPort], true)) $ports[] = $port;
        }
        return $ports;
    }

    public function reconcileMapping(SmartDnsInstance $instance): ?string
    {
        return DB::transaction(function () use ($instance) {
            $entry = SmartDnsInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $config = $entry->configuration;
            $route = $config['managed_tunnel'] ?? null;
            if (!$route) return null;
            $tunnel = ServerTunnel::whereKey($route['id'])->lockForUpdate()->first();
            $apply = $tunnel?->operations()->whereIn('action', ['apply', 'reconfigure'])->latest('id')->first();
            if (in_array($apply?->status, ['queued', 'running'], true) && !$apply->deadline->isPast()) return null;

            $ingress = $entry->ingress;
            if (!$ingress?->server || !$entry->server) return null;
            $samePair = $tunnel && (int) $tunnel->foreign_server_id === (int) $entry->managed_server_id
                && (int) $tunnel->iran_server_id === (int) $ingress->managed_server_id;
            $ports = $samePair && $tunnel->status !== 'deleted'
                ? $this->mappingPorts($tunnel, (int) $entry->doh_port) : [];

            if ($ports) {
                if (!($tunnel->settings['enabled'] ?? true) || $tunnel->status === 'stopped') return null;
                $updated = $route;
                if (!in_array((int) $route['port'], $ports, true)) $updated['port'] = $ports[0];
                if ($route === $updated && (int) ($config['relay_port'] ?? 0) === (int) $updated['port']) return null;
                $message = 'نگاشت فعلی تونل پیدا شد و پورت داخلی Smart DNS اصلاح شد.';
            } else {
                $updated = $this->provision($ingress->server, $entry->server, $ingress->dns_primary,
                    (int) $entry->doh_port, $entry->name);
                if ($samePair && $route['owned'] && $route['id'] !== $updated['id']) {
                    $pending = $config['retiring_tunnels'] ?? [];
                    $pending[] = $route + ['wait_for_repair' => true];
                    $config['retiring_tunnels'] = array_values(array_column($pending, null, 'id'));
                }
                $message = $updated['owned']
                    ? 'نگاشت HTTPS قبلی پیدا نشد. راه‌اندازی تونل جایگزین در صف قرار گرفت.'
                    : 'نگاشت HTTPS قبلی پیدا نشد. Smart DNS به نگاشت سازگار دیگری متصل شد.';
            }
            $config['managed_tunnel'] = $updated;
            $config['relay_port'] = $updated['port'];
            $entry->update(['configuration' => $config]);
            $instance->refresh();
            return $message;
        }, 3);
    }

    public function retry(SmartDnsInstance $instance): void
    {
        $route = $instance->configuration['managed_tunnel'] ?? null;
        if (!$route || !$route['owned']) return;
        $tunnel = ServerTunnel::find($route['id']);
        if (!$tunnel || $tunnel->status === 'deleted') return;
        $apply = $tunnel->operations()->where('action', 'apply')->latest('id')->first();
        if (in_array($apply?->status, ['failed', 'cancelled'], true)) $this->manager->queue('apply', $tunnel, null);
    }

    public function remove(array $route): bool
    {
        if (!$route['owned']) return true;
        $tunnel = ServerTunnel::find($route['id']);
        if (!$tunnel || $tunnel->status === 'deleted') return true;
        $delete = $tunnel->operations()->where('action', 'delete')->latest('id')->first();
        if (in_array($delete?->status, ['queued', 'running'], true) && !$delete->deadline->isPast()) return false;
        $this->manager->queue('delete', $tunnel, null);
        return false;
    }
}
