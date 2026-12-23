<?php

namespace App\Services;

use App\Jobs\TransferVpn;
use App\Models\{IpsecInstance, ManagedServer, OutlineInstance, SmartDnsInstance, VpnOperation};
use Illuminate\Support\Facades\{Cache, DB};
use RuntimeException;
use Throwable;

final class ManagedVpnTransfer
{
    private const SERVICES = [
        'ipsec' => [IpsecInstance::class, IpsecService::class],
        'outline' => [OutlineInstance::class, OutlineService::class],
        'smartdns' => [SmartDnsInstance::class, SmartDnsService::class],
    ];

    public static function supports(string $type): bool
    {
        return isset(self::SERVICES[$type]);
    }

    public function enqueue(string $type, IpsecInstance|OutlineInstance|SmartDnsInstance $source, array $settings, bool $offline): void
    {
        $destination = ManagedServer::whereKey($settings['managed_server_id'])->lockForUpdate()->firstOrFail();
        abort_if($destination->status === 'removing', 422, 'سرور مقصد در حال حذف است.');
        $target = (clone $source)->fill($settings)->unsetRelations();
        $this->checkDestination($target);
        $operation = VpnOperation::create([
            'service_type' => $type, 'instance_id' => $source->id, 'action' => 'transfer',
            'status' => 'queued', 'progress' => 0, 'log' => 'انتقال سرویس در صف قرار گرفت.',
            'transfer_context' => ['settings' => $settings, 'offline' => $offline, 'phase' => 'queued'],
        ]);
        TransferVpn::dispatch($operation->id)->afterCommit();
    }

    public function execute(VpnOperation $operation): bool
    {
        $type = $operation->service_type;
        [$model, $adapter] = self::SERVICES[$type];
        $service = app($adapter);
        $lock = Cache::lock($type.':sync:'.$operation->instance_id, 1410);
        if (!$lock->get()) return false;
        $destinationLock = null;
        try {
            if (!in_array($operation->refresh()->status, ['queued', 'running'], true)) return true;
            $context = $operation->transfer_context;
            $source = $model::with('server')->findOrFail($operation->instance_id);
            $target = (clone $source)->fill($context['settings'])->unsetRelations();
            $smartDnsRoute = $target instanceof SmartDnsInstance ? ($target->configuration['managed_tunnel'] ?? null) : null;
            $destinationLock = Cache::lock('managed-vpn:destination:'.$target->managed_server_id, 1410);
            if (!$destinationLock->get()) {
                $destinationLock = null;
                return false;
            }
            try {
                if ($context['phase'] === 'restoring') {
                    $this->restore($service, $source, $target, $operation, $context);
                    return true;
                }
                $this->checkDestination($target);
                if (!$target->server || $target->server->status === 'removing') throw new RuntimeException('سرور مقصد در دسترس نیست.');
                if ($context['phase'] === 'queued' && $smartDnsRoute && !app(SmartDnsTunnel::class)->ready($smartDnsRoute, $target)) {
                    if ($operation->progress < 10) $operation->recordProgress(10, 'در انتظار آماده‌شدن تونل خروجی جدید.');
                    TransferVpn::dispatch($operation->id)->delay(now()->addSeconds(30));
                    return true;
                }
                // Even a legacy manual request must try a clean shutdown first.
                if ($context['phase'] === 'queued') {
                    $context['offline'] = false;
                    $this->phase($operation, $context, 'stopping', 20, 'ثبت مصرف و توقف سرویس روی مبدأ.');
                }
                if ($context['phase'] === 'stopping') {
                    if (!$context['offline'] && ($source->enabled || $type === 'outline' || ($type === 'ipsec' && $source->status !== 'stopped'))) {
                        $this->stopSource($service, $source, $operation, $context);
                    }
                    $this->phase($operation, $context, 'activating', 55, 'اعمال اطلاعات سرویس روی مقصد.');
                }
                if ($target->enabled) {
                    if ($smartDnsRoute) $service->activateTransfer($target);
                    else $service->applyHost($target, true);
                }
                DB::transaction(function () use ($operation, $source, $target, $context, $type) {
                    $row = $source->newQuery()->whereKey($source->id)->lockForUpdate()->firstOrFail();
                    $retiringHosts = $row instanceof SmartDnsInstance ? ($row->configuration['retiring_hosts'] ?? []) : [];
                    $row->fill($context['settings']);
                    if ($row instanceof SmartDnsInstance && (int) $source->managed_server_id !== (int) $row->managed_server_id) {
                        $retiringHosts[$source->managed_server_id] = ['owner' => $source->owner_id];
                        unset($retiringHosts[$row->managed_server_id]);
                        $row->configuration = array_replace($row->configuration ?? [], ['retiring_hosts' => $retiringHosts]);
                    }
                    if ($target instanceof SmartDnsInstance && !empty($target->configuration['managed_tunnel'])) {
                        $target->ingress->save();
                    }
                    if ($target instanceof IpsecInstance && $target->isDirty('psk')) $row->psk = $target->psk;
                    if ($target->isDirty('recovery_certificate')) $row->recovery_certificate = $target->recovery_certificate;
                    $row->fill([
                        'status' => $target->enabled ? 'ready' : ($type === 'ipsec' ? 'stopped' : 'disabled'),
                        'last_error' => null, 'last_synced_at' => now(),
                    ])->save();
                    $warning = $context['offline'] ? ' پاک‌سازی سرور قبلی پس از بازگشت دسترسی پیگیری می‌شود.' : '';
                    if ($context['offline'] && !($source instanceof SmartDnsInstance)) {
                        $cleanup = new VpnCleanup($type, $source->id);
                        $cleanup->host($source->server, ['owner' => $source->owner_id], defer: true);
                        $warning = $cleanup->save();
                    }
                    $operation->recordProgress(100, 'مقصد آماده است. آدرس یا دامنهٔ اتصال کاربران را روی مسیر جدید بررسی کنید.'.$warning, 'succeeded');
                    $operation->update(['transfer_context' => null]);
                });
            } catch (Throwable $error) {
                if ($operation->refresh()->status === 'succeeded') return true;
                report($error);
                $context['target_touched'] = $context['target_touched'] ?? $context['phase'] === 'activating';
                $context['source_touched'] = $context['source_touched']
                    ?? ($context['phase'] !== 'queued' && $error->getCode() !== 1001);
                $this->phase($operation, $context, 'restoring', 85, 'انتقال کامل نشد. در حال جمع‌کردن تنظیمات مقصد.');
                $this->restore($service, $source, $target, $operation, $context);
            }
            return true;
        } finally {
            $destinationLock?->release();
            $lock->release();
        }
    }

    private function stopSource(
        IpsecService|OutlineService|SmartDnsService $service,
        IpsecInstance|OutlineInstance|SmartDnsInstance $source,
        VpnOperation $operation,
        array &$context,
    ): void
    {
        if ($source->server) {
            try {
                $service->stopHost($source);
                return;
            } catch (RuntimeException $error) {
                if (!VpnTransferService::sourceConnectionUnavailable($error)) {
                    throw $error;
                }
            }
        }
        $context['offline'] = true;
        $context['source_touched'] = false;
        $this->phase($operation, $context, 'stopping', 35, 'مبدأ در دسترس نیست. انتقال با اطلاعات ذخیره‌شدهٔ پنل ادامه دارد.');
    }

    private function restore(object $service, object $source, object $target, VpnOperation $operation, array $context): void
    {
        if ($source instanceof SmartDnsInstance && !empty($target->configuration['managed_tunnel'])) {
            $route = $target->configuration['managed_tunnel'];
            if (($context['target_touched'] ?? false) && $source->enabled && $source->ingress) {
                $service->applyHost($source->ingress, true, $source);
            }
            if ($route['owned']) {
                $config = $source->configuration;
                $pending = $config['retiring_tunnels'] ?? [];
                $pending[] = $route;
                $config['retiring_tunnels'] = array_values(array_column($pending, null, 'id'));
                $source->update(['configuration' => $config]);
            }
        }
        if ($context['target_touched'] ?? false) {
            if ($target->server) {
                app(ManagedVpnHost::class)->request($operation->service_type, $target->server, 'remove', ['owner' => $target->owner_id]);
            }
        }
        if (!$context['offline'] && ($context['source_touched'] ?? false) && $source->enabled && $source->server) {
            // The source row has remained authoritative throughout the attempted move.
            $service->applyHost($source, true);
        }
        if ($context['unconfirmed_stop'] ?? false) {
            $operation->fail('توقف سرور مبدأ تأیید نشد. مقصد فعال نشد. پس از برقراری دسترسی به مبدأ دوباره تلاش کنید.');
            $operation->update(['transfer_context' => null]);
            return;
        }
        $operation->fail($source instanceof SmartDnsInstance
            ? 'انتقال Smart DNS کامل نشد. وضعیت مقصد، گواهی و پورت‌ها را بررسی کنید.'
            : ($context['offline']
            ? 'بازیابی روی مقصد کامل نشد. وضعیت گواهی، پورت‌ها و دسترسی مقصد را بررسی کنید.'
            : 'انتقال کامل نشد. گزارش سرورهای مبدأ و مقصد را بررسی کنید.'));
        $operation->update(['transfer_context' => null]);
    }

    private function phase(VpnOperation $operation, array &$context, string $phase, int $progress, string $message): void
    {
        $context['phase'] = $phase;
        $operation->update(['transfer_context' => $context]);
        $operation->recordProgress($progress, $message);
    }

    private function checkDestination(IpsecInstance|OutlineInstance|SmartDnsInstance $target): void
    {
        $conflicts = $target->newQuery()->where('managed_server_id', $target->managed_server_id)->whereKeyNot($target->id);
        if ($target instanceof OutlineInstance) $conflicts->where('port', $target->port);
        abort_if($conflicts->exists(), 422, 'سرور یا پورت مقصد قبلاً برای این سرویس رزرو شده است.');
    }
}
