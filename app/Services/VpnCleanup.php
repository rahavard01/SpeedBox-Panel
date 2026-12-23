<?php

namespace App\Services;

use App\Jobs\CleanupVpn;
use App\Models\{AnyConnectInstance, IpsecInstance, ManagedServer, OpenVpnInstance, OpenVpnNode,
    OutlineInstance, ServerTunnel, SmartDnsInstance, WireGuardInstance};
use Illuminate\Support\Facades\{Cache, Crypt, DB, Log, Schema};
use RuntimeException;
use Throwable;

/**
 * Build a removal plan while the old identities still exist. Persist only the
 * unfinished parts in the same transaction that detaches the old assignment.
 */
final class VpnCleanup
{
    private const TABLE = 'speedbox_vpn_cleanup';
    private array $pending = [];

    public function __construct(private string $type, private int $instance) {}

    public function host(?ManagedServer $server, array $policy, string $part = 'exit', bool $defer = false, ?callable $before = null): void
    {
        if (!$server) throw new RuntimeException('مشخصات سرور قبلی پیدا نشد.');
        $task = [
            'type' => $this->type, 'instance' => $this->instance, 'part' => $part,
            'server' => (int) $server->id, 'port' => (int) $server->ssh_port, 'host' => $server->host, 'fingerprint' => $server->host_fingerprint,
            'policy' => $policy,
        ];
        if (!$defer) {
            try {
                if ($before) $before();
                self::remove($server, $task);
                return;
            } catch (RuntimeException $error) {
                if (!VpnTransferService::sourceConnectionUnavailable($error)) throw $error;
            }
        }
        $this->pending[] = $task;
    }

    public function path(WireGuardInstance|AnyConnectInstance $source, WireGuardInstance|AnyConnectInstance|null $target = null): void
    {
        $wg = $source instanceof WireGuardInstance;
        $adapter = $wg ? app(WireGuardService::class) : app(AnyConnectService::class);
        $defer = $target !== null;
        if (!$target || (int) $target->managed_server_id !== (int) $source->managed_server_id) {
            $policy = $wg ? [
                'owner_id' => $source->owner_id, 'interface' => $source->interface, 'network' => $source->network,
                'mtu' => (int) $source->mtu, 'listen_port' => (int) $source->listen_port,
            ] : $adapter->policy($source);
            $this->host($source->server, $policy, 'exit', $defer);
        }
        if (!$source->ingress_server_id || !($wg ? $source->site_keys : $source->link_keys)) return;
        foreach (['iran' => $source->ingress, 'foreign' => $source->server] as $side => $server) {
            if ($target?->ingress_server_id && in_array($server?->id, [(int)$target->managed_server_id, (int)$target->ingress_server_id], true)) continue;
            $this->host($server, $wg ? $adapter->sitePolicy($source, $side) : $adapter->linkPolicy($source, $side), $side, $defer);
        }
    }

    public function node(OpenVpnInstance $pool, OpenVpnNode $node, array $offline = []): void
    {
        $policy = ['owner' => $pool->owner_id, 'id' => $node->id, 'port' => $pool->port,
            'protocol' => $pool->protocol, 'network' => $node->network, 'dns' => $pool->dns];
        $this->host($node->server, $policy, 'exit', isset($offline['exit']));
        if (!$node->ingress_server_id) return;
        foreach (['exit' => $node->server, 'entry' => $node->ingress] as $side => $server) {
            $this->host($server, $policy + ['side' => $side], $side.'_link', isset($offline[$side]));
        }
    }

    public function tunnel(array $route): void
    {
        if (empty($route['owned'])) return;
        $tunnel = ServerTunnel::find($route['id']);
        if (!$tunnel || $tunnel->status === 'deleted') return;
        $this->pending[] = ['type' => 'smartdns', 'instance' => $this->instance, 'part' => 'tunnel',
            'route' => $route, 'signature' => self::signature($tunnel)];
    }

    private static function signature(ServerTunnel $tunnel): string
    {
        return hash('sha256', serialize([$tunnel->iran_server_id, $tunnel->foreign_server_id,
            $tunnel->tunnel_port, $tunnel->settings, $tunnel->getRawOriginal('created_at')]));
    }

    public function save(): string
    {
        foreach ($this->pending as $task) {
            DB::table(self::TABLE)->insert([
                'payload' => Crypt::encryptString(json_encode($task, JSON_THROW_ON_ERROR)),
                'due_at' => time() + 60, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return $this->pending ? ' پاک‌سازی مسیر قبلی هنوز تأیید نشد و خودکار پیگیری می‌شود. ممکن است مسیر قبلی همچنان فعال باشد.' : '';
    }

    public static function dispatchDue(): void
    {
        if (!Schema::hasTable(self::TABLE)) return;
        foreach (DB::table(self::TABLE)->where('due_at', '<=', time())->orderBy('due_at')->limit(6)->pluck('id') as $id) {
            if (DB::table(self::TABLE)->where('id', $id)->where('due_at', '<=', time())->update(['due_at'=>time()+600])) {
                CleanupVpn::dispatch($id);
            }
        }
    }

    public static function retry(int $id): void
    {
        $row = DB::table(self::TABLE)->find($id);
        if (!$row) return;
        $task = json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR);
        $type = $task['type'];
        $key = $type === 'wireguard' ? 'wireguard:instance:' : $type.':sync:';
        $lock = Cache::lock($key.$task['instance'], 450);
        $destination = null;
        $acquired = $lock->get();
        try {
            if ($acquired && DB::table(self::TABLE)->where('id', $id)->exists()) {
                if ($task['part'] === 'tunnel') {
                    $done = self::removeTunnel($task);
                } else {
                    $destination = Cache::lock('managed-vpn:destination:'.$task['server'], 450);
                    $done = $destination->get() && self::retryHost($task);
                }
                if ($done) {
                    DB::table(self::TABLE)->where('id', $id)->delete();
                    return;
                }
            }
        } catch (Throwable $error) {
            Log::warning('Deferred VPN cleanup pending', ['cleanup_id' => $id, 'type' => $type, 'exception' => get_class($error)]);
        } finally {
            $destination?->release();
            if ($acquired) $lock->release();
        }
        DB::table(self::TABLE)->where('id', $id)->update(['attempts' => $row->attempts + 1,
            'due_at' => time() + min(900, 60 * 2 ** min(4, $row->attempts)), 'updated_at' => now()]);
    }

    private static function removeTunnel(array $task): bool
    {
        $route = $task['route'];
        $tunnel = ServerTunnel::find($route['id']);
        if (!$tunnel || $tunnel->status === 'deleted') return true;
        if (self::signature($tunnel) !== $task['signature']
            || SmartDnsInstance::where('configuration->managed_tunnel->id', $tunnel->id)->exists()) return true;
        return app(SmartDnsTunnel::class)->remove($route);
    }

    private static function retryHost(array $task): bool
    {
        $id = $task['server'];
        $server = ManagedServer::find($id);
        if (!$server || $server->status === 'removing' || $server->host !== $task['host']
            || (int)$server->ssh_port !== $task['port'] || ($task['fingerprint'] && $server->host_fingerprint !== $task['fingerprint'])) {
            throw new RuntimeException('Old host identity not confirmed.');
        }
        // Never replay a stale removal against a route which has since moved back.
        // Per-node / per-owner helpers independently verify ownership on the host.
        $assigned = match ($task['type']) {
            'ipsec' => IpsecInstance::where('managed_server_id', $id)->exists(),
            'smartdns' => SmartDnsInstance::where('managed_server_id', $id)->exists(),
            'outline' => OutlineInstance::where('managed_server_id', $id)->where('owner_id', $task['policy']['owner'])->exists(),
            'openvpn' => OpenVpnNode::whereKey($task['policy']['id'])->exists(),
            'anyconnect', 'wireguard' => self::pathInUse($task),
        };
        if (!$assigned) {
            $server->requirePinnedHostKey = (bool) $task['fingerprint'];
            if ($task['type'] === 'openvpn' && $task['part'] === 'exit') {
                $task['policy']['detached'] = true;
            }
            self::remove($server, $task);
        }
        return true;
    }

    private static function pathInUse(array $task): bool
    {
        $model = $task['type'] === 'wireguard' ? WireGuardInstance::class : AnyConnectInstance::class;
        $current = $model::find($task['instance']);
        if (!$current) return false;
        if ($task['part'] === 'exit') return (int)$current->managed_server_id === $task['server'];
        return $current->ingress_server_id && in_array($task['server'],
            [(int)$current->managed_server_id, (int)$current->ingress_server_id], true);
    }

    private static function remove(ManagedServer $server, array $task): void
    {
        $policy = $task['policy'];
        $action = $task['part'] === 'exit' ? 'remove' : 'remove_link';
        if ($task['type'] === 'wireguard') {
            $remote = app(WireGuardRemote::class);
            $instance = (new WireGuardInstance())->setRelation('server', $server)->setRelation('ingress', $server);
            $result = $action === 'remove' ? $remote->call($instance, 'remove', $policy)
                : $remote->site($instance, $task['part'], 'remove', $policy);
            if (($result['removed'] ?? false) !== true) throw new RuntimeException('پاک‌سازی WireGuard تأیید نشد.');
        } elseif ($task['type'] === 'anyconnect') {
            app(AnyConnectRemote::class)->request($server, $action, $policy);
        } else {
            app(ManagedVpnHost::class)->request($task['type'], $server, $action, $policy);
        }
    }
}
