<?php

namespace App\Services;

use App\Jobs\TransferVpn;
use App\Models\{AnyConnectInstance, ManagedServer, OpenVpnNode, VpnOperation, WireGuardInstance};
use Illuminate\Support\Facades\{Cache, DB};
use RuntimeException;
use Throwable;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final class VpnTransferService
{
    public function __construct(
        private readonly WireGuardService $wireguard,
        private readonly WireGuardRemote $wireguardRemote,
        private readonly AnyConnectService $anyconnect,
        private readonly AnyConnectRemote $anyconnectRemote,
    ) {
    }

    public static function routeChanged(WireGuardInstance|AnyConnectInstance $source, array $target): bool
    {
        return (int) $source->managed_server_id !== (int) $target['managed_server_id']
            || (int) $source->ingress_server_id !== (int) ($target['ingress_server_id'] ?? 0);
    }

    /** Called inside the service-row transaction and the service's normal lock. */
    public function enqueue(string $type, WireGuardInstance|AnyConnectInstance $source, array $settings, bool $offline = false): void
    {
        abort_if(VpnOperation::pending($type, $source->id), 422, 'عملیات قبلی سرویس هنوز تکمیل نشده است.');
        $entry = (int) ($settings['ingress_server_id'] ?? 0);
        $exit = (int) $settings['managed_server_id'];
        $hosts = ManagedServer::whereIn('id', array_unique(array_filter([
            $source->managed_server_id, $source->ingress_server_id, $entry, $exit,
        ])))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_if($entry === $exit || !$hosts->has($exit) || ($entry && !$hosts->has($entry)), 422, 'مسیر جدید معتبر نیست.');
        abort_if($hosts->contains(fn ($host) => $host->status === 'removing'), 422, 'یکی از سرورهای مسیر در حال حذف است.');
        $oldEdge = (int) ($source->ingress_server_id ?: $source->managed_server_id);
        $requestedEndpoint = $settings['endpoint_host'] ?? '';
        $endpoint = $source->endpoint_host;
        if ($offline && $source instanceof WireGuardInstance && $oldEdge !== ($entry ?: $exit)
            && filter_var($endpoint, FILTER_VALIDATE_IP)) {
            $endpoint = $requestedEndpoint !== '' && $requestedEndpoint !== $endpoint ? $requestedEndpoint : $hosts[$entry ?: $exit]->host;
        }
        $settings['endpoint_host'] = $endpoint;
        $settings['endpoint_port'] = $source->endpoint_port;
        $settings['listen_port'] = $entry ? $source->listen_port : $source->endpoint_port;
        $settings['network'] = $source->network;
        $settings['ingress_server_id'] = $entry ?: null;
        $settings['link_network'] = $entry ? $source->link_network : null;
        if ($type === 'wireguard') {
            $settings['mtu'] = $entry ? min(1300, (int) $source->mtu) : $source->mtu;
            $settings['mode'] = $entry ? 'tunnel' : 'direct';
            $settings['auto_network'] = $source->auto_network;
            $settings['auto_link_network'] = $entry && $source->auto_link_network;
            $settings['tunnel_port'] = $entry ? $source->tunnel_port : null;
            $settings['site_keys'] = $entry ? $source->site_keys : null;
            if ($entry && !$settings['site_keys']) {
                $settings['link_network'] = $this->wireguard->freeLinkNetwork([$entry, $exit], [$source->network]);
                $settings['tunnel_port'] = $this->wireguard->freeLinkPort([$entry, $exit], [$settings['listen_port'], $settings['endpoint_port']]);
                $settings['site_keys'] = $this->linkKeys(true);
            }
        } else {
            $settings['link_port'] = $entry ? $source->link_port : null;
            $settings['link_keys'] = $entry ? $source->link_keys : null;
            if ($entry && !$settings['link_keys']) {
                $settings = app(AnyConnectNetwork::class)->allocate($settings, $source->id);
                $settings['link_keys'] = $this->linkKeys(false);
            }
        }

        $target = clone $source;
        $target->fill($settings);
        $this->checkReservations($target);
        $job = VpnOperation::create([
            'service_type' => $type, 'instance_id' => $source->id, 'action' => 'transfer',
            'status' => 'queued', 'progress' => 0, 'log' => 'انتقال سرویس در صف قرار گرفت.',
            'transfer_context' => [
                'settings' => $settings, 'phase' => 'queued', 'offline' => $offline,
                'requested_endpoint' => $requestedEndpoint,
            ],
        ]);
        TransferVpn::dispatch($job->id)->afterCommit();
    }

    private function linkKeys(bool $shared): array
    {
        [$a, $b] = WireGuardService::keyPair();
        [$c, $d] = WireGuardService::keyPair();
        $keys = ['iran' => ['private' => $a, 'public' => $b], 'foreign' => ['private' => $c, 'public' => $d]];
        if ($shared) $keys['psk'] = base64_encode(random_bytes(32));
        return $keys;
    }

    private function checkReservations(WireGuardInstance|AnyConnectInstance $target): void
    {
        if ($target instanceof WireGuardInstance) WireGuardNetworks::check($target->getAttributes(), $target->id);
        if ($target instanceof AnyConnectInstance) AnyConnectNetwork::checkTarget($target);
        $using = $this->ports($target);
        foreach ([WireGuardInstance::class, AnyConnectInstance::class] as $type) {
            $instances = $type::where(fn ($q) => $q->whereIn('managed_server_id', array_keys($using))
                ->orWhereIn('ingress_server_id', array_keys($using)));
            if ($target instanceof $type) $instances->whereKeyNot($target->id);
            foreach ($instances->get() as $instance) {
                foreach ($this->ports($instance) as $host => $ports) {
                    abort_if(array_intersect($using[$host] ?? [], $ports), 422, 'یکی از پورت‌های مسیر جدید رزرو شده است.');
                }
                abort_if((int) $target->managed_server_id === (int) $instance->managed_server_id
                    && $instance->network === $target->network, 422, 'شبکهٔ داخلی روی سرور جدید رزرو شده است.');
            }
        }
        foreach (OpenVpnNode::with('instance')->where(fn ($q) => $q->whereIn('managed_server_id', array_keys($using))
            ->orWhereIn('ingress_server_id', array_keys($using)))->get() as $node) {
            foreach (array_filter([$node->managed_server_id, $node->ingress_server_id]) as $host) {
                abort_if(array_intersect($using[$host] ?? [], [(int) $node->instance->port, (int) $node->link_port]),
                    422, 'یکی از پورت‌های مسیر جدید در OpenVPN رزرو شده است.');
            }
            abort_if((int) $target->managed_server_id === (int) $node->managed_server_id && $node->network === $target->network,
                422, 'شبکهٔ داخلی روی سرور جدید رزرو شده است.');
        }
    }

    private function ports(WireGuardInstance|AnyConnectInstance $instance): array
    {
        $ports = [$instance->managed_server_id => [(int) $instance->listen_port]];
        if ($instance->ingress_server_id) {
            $link = (int) ($instance->tunnel_port ?? $instance->link_port);
            $ports[$instance->managed_server_id][] = $link;
            $ports[$instance->ingress_server_id] = [(int) $instance->endpoint_port, $link];
            abort_if(in_array($link, [(int) $instance->endpoint_port, (int) $instance->listen_port], true), 422,
                'پورت ارتباط دو سرور با پورت کاربران مشترک است.');
        }
        return $ports;
    }

    public function execute(int $id): bool
    {
        $job = VpnOperation::findOrFail($id);
        if (!in_array($job->status, ['queued', 'running'], true)) return true;
        $type = $job->service_type;
        if (ManagedVpnTransfer::supports($type)) return app(ManagedVpnTransfer::class)->execute($job);
        $lockName = ($type === 'wireguard' ? 'wireguard:instance:' : 'anyconnect:sync:').$job->instance_id;
        $lock = Cache::lock($lockName, 1410);
        if (!$lock->get()) return false;
        try {
            $class = $type === 'wireguard' ? WireGuardInstance::class : AnyConnectInstance::class;
            $source = $class::with('server', 'ingress')->findOrFail($job->instance_id);
            $context = $job->transfer_context;
            $target = clone $source;
            $target->fill($context['settings'])->unsetRelations()->load('server', 'ingress');
            if ($context['offline'] ?? false) {
                $this->recover($job, $source, $target, $context);
                return true;
            }
            if (in_array($context['phase'], ['cutover', 'importing', 'activating', 'restoring'], true)) {
                $this->restore($job, $source, $target, $context);
                return true;
            }
            try {
                if ($this->sourceUnavailable($source)) {
                    $context['offline'] = true;
                    $oldEdge = $source->ingress_server_id ?: $source->managed_server_id;
                    $newEdge = $target->ingress ?: $target->server;
                    if ($source instanceof WireGuardInstance && $newEdge && (int) $oldEdge !== (int) $newEdge->id
                        && filter_var($source->endpoint_host, FILTER_VALIDATE_IP)) {
                        $requested = $context['requested_endpoint'] ?? '';
                        $target->endpoint_host = $requested !== '' && $requested !== $source->endpoint_host
                            ? $requested : $newEdge->host;
                        $context['settings']['endpoint_host'] = $target->endpoint_host;
                    }
                    $job->update(['transfer_context' => $context]);
                    $job->recordProgress(10, 'مبدأ در دسترس نیست. بازیابی با اطلاعات ذخیره‌شدهٔ پنل ادامه دارد.');
                    $this->recover($job, $source, $target, $context);
                    return true;
                }
                $oldEdge = $source->ingress_server_id ?: $source->managed_server_id;
                $newEdge = $target->ingress_server_id ?: $target->managed_server_id;
                if ((int) $oldEdge !== (int) $newEdge && filter_var($source->endpoint_host, FILTER_VALIDATE_IP)) {
                    if ($source instanceof WireGuardInstance && $source->ingress) {
                        try {
                            app(SshExecutor::class)->run($source->ingress, 'true', 15);
                        } catch (RuntimeException $error) {
                            if (!self::sourceConnectionUnavailable($error)) throw $error;
                            $requested = $context['requested_endpoint'] ?? '';
                            $target->endpoint_host = $requested && $requested !== $source->endpoint_host
                                ? $requested : ($target->ingress ?: $target->server)->host;
                            $context['settings']['endpoint_host'] = $target->endpoint_host;
                            $context['entry_offline'] = true;
                            $job->recordProgress(12, 'ورودی قبلی قطع است. فایل اتصال جدید را پس از انتقال دانلود کنید.');
                            $this->remote($source)->withinBudget(820, fn () => $this->move($job, $source, $target, $context));
                            return true;
                        }
                    }
                    $job->fail('آدرس داخل فایل قبلی IP است. برای حفظ فایل باید IP عمومی قبلی هم به مقصد جدید برسد.');
                    $job->update(['transfer_context' => null]);
                    return true;
                }
                $this->remote($source)->withinBudget(820, fn () => $this->move($job, $source, $target, $context));
            } catch (Throwable $error) {
                $job->refresh();
                if ($job->status === 'succeeded') return true;
                $context = $job->transfer_context;
                if (in_array($context['phase'], ['cutover', 'importing', 'activating', 'restoring'], true)) {
                    $this->restore($job, $source, $target, $context);
                } else {
                    $this->discardPreparedTarget($source, $target);
                    $job->fail($error->getMessage());
                    $job->update(['transfer_context' => null]);
                }
            }
            return true;
        } finally {
            $lock->release();
        }
    }

    public static function sourceStateMissing(Throwable $error): bool
    {
        $message = $error->getMessage();
        $decoded = json_decode($message, true);
        return in_array(is_array($decoded) ? ($decoded['error'] ?? null) : $message, [
            'managed state missing; refusing quota reset',
            'AnyConnect instance is not installed',
        ], true);
    }

    public function queueMissingSourceRecovery(VpnOperation $operation, WireGuardInstance|AnyConnectInstance $source): void
    {
        DB::transaction(function () use ($operation, $source) {
            $message = 'وضعیت سرویس روی سرور پیدا نشد. بازیابی با اطلاعات ذخیره‌شدهٔ پنل در صف قرار گرفت.';
            $operation->fail($message);
            $source->update(['status' => 'failed', 'last_error' => $message]);
            $this->enqueue($operation->service_type, $source, [
                'managed_server_id' => $source->managed_server_id,
                'ingress_server_id' => $source->ingress_server_id,
            ], true);
        });
    }

    public static function sourceConnectionUnavailable(RuntimeException $error): bool
    {
        if ($error instanceof ProcessTimedOutException) return true;
        if ($error->getCode() !== 1001) return false;
        // Never treat rejected credentials or a changed identity as an outage.
        return !preg_match('/permission denied|authentication failed|host key verification failed|identification has changed|تأیید ورود|اطلاعات اتصال|ذخیره کلید/i', $error->getMessage());
    }

    private function sourceUnavailable(WireGuardInstance|AnyConnectInstance $source): bool
    {
        if (!$source->server) return true;
        try {
            if ($source instanceof WireGuardInstance) {
                $this->wireguardRemote->withinBudget(40, fn () =>
                    $this->wireguardRemote->call($source, 'status', $this->wireguard->policy($source)));
            } else {
                $this->anyconnectRemote->withinBudget(40, fn () =>
                    $this->anyconnectRemote->request($source->server, 'report', $this->anyconnect->policy($source)));
            }
        } catch (RuntimeException $error) {
            if (self::sourceConnectionUnavailable($error) || self::sourceStateMissing($error)) {
                return true;
            }
            throw $error;
        }
        return false;
    }

    private function recover(VpnOperation $job, WireGuardInstance|AnyConnectInstance $source, WireGuardInstance|AnyConnectInstance $target, array $context): void
    {
        $sourceKeyChanged = false;
        try {
            $this->remote($target)->withinBudget(820, function () use ($job, $source, $target, &$context, &$sourceKeyChanged) {
                $this->checkReservations($target);
                $job->recordProgress(20, 'آماده‌سازی مقصد از داده‌های ذخیره‌شدهٔ پنل.');
                $material = [];
                if ($source instanceof WireGuardInstance) {
                    $private = $context['recovery_key'] ?? $source->recovery_key;
                    $decoded = $private ? base64_decode($private, true) : false;
                    if (!$decoded || strlen($decoded) !== 32) {
                        [$private, $public] = WireGuardService::keyPair();
                    } else {
                        $public = base64_encode(sodium_crypto_scalarmult_base($decoded));
                    }
                    $sourceKeyChanged = $public !== $source->public_key || $target->endpoint_host !== $source->endpoint_host;
                    $target->public_key = $public;
                    $target->recovery_key = $private;
                    $context['recovery_key'] = $private;
                    $job->update(['transfer_context' => $context]);
                    $peers = $source->peers()->get()->mapWithKeys(fn ($peer) => [
                        $peer->public_key => ['rx' => (int) $peer->rx_total, 'tx' => (int) $peer->tx_total],
                    ])->all();
                    $material = ['private' => $private, 'public_key' => $public, 'peers' => $peers];
                    if (!($context['prepared'] ?? false)) {
                        $check = $this->wireguardRemote->call(
                            $target,
                            'preflight',
                            $this->wireguard->policy($target),
                            candidates: [$target->network],
                        );
                        if (!in_array($target->network, $check['networks'], true)) {
                            throw new RuntimeException('شبکهٔ داخلی WireGuard روی مقصد قابل استفاده نیست.');
                        }
                    }
                } else {
                    $backup = ManagedServiceCertificate::backup($source->recovery_certificate, $source->endpoint_host);
                    $settings = $target->certificate_config ?? ['mode' => 'existing'];
                    if (($settings['mode'] ?? null) === 'content') $material = $settings;
                    elseif ($backup) $material = ['mode' => 'content'] + $backup;
                    elseif ($error = app(AnyConnectCertificate::class)->prepare($target, $this->anyconnect->policy($target))) {
                        throw new RuntimeException($error);
                    }
                }
                if (!($context['prepared'] ?? false)) {
                    $this->prepare($target, $material);
                    $context['prepared'] = true;
                    $context['phase'] = 'activating';
                    $job->update(['transfer_context' => $context]);
                }
                if ($target->enabled) $this->activate($target);
                DB::transaction(function () use ($job, $source, $target, $context, $sourceKeyChanged) {
                    $row = $source->newQuery()->whereKey($source->id)->lockForUpdate()->firstOrFail();
                    if ($target instanceof WireGuardInstance) {
                        $row->public_key = $target->public_key;
                        $row->recovery_key = $target->recovery_key;
                        $target->peers()->update(['last_handshake' => 0]);
                    }
                    $row->update($context['settings'] + [
                        'last_synced_at' => now(), 'last_error' => null,
                        'status' => $target->enabled ? 'ready' : ($target instanceof WireGuardInstance ? 'disabled' : 'stopped'),
                    ]);
                    $cleanup = new VpnCleanup($job->service_type, $source->id);
                    $cleanup->path($source, $target);
                    $job->recordProgress(100, $this->completion($source, $target).$cleanup->save()
                        .($sourceKeyChanged ? ' فایل اتصال تازه را برای دستگاه‌ها دانلود کنید.' : ''), 'succeeded');
                    $job->update(['transfer_context' => null]);
                });
            });
        } catch (Throwable $error) {
            if ($job->refresh()->status === 'succeeded') return;
            if ($context['prepared'] ?? false) {
                if ($target->ingress_server_id) $this->stopLink($target, true);
                if ($target instanceof WireGuardInstance && (int) $target->managed_server_id === (int) $source->managed_server_id) {
                    $this->wireguardRemote->call($target, 'remove', $this->wireguard->policy($target));
                } else {
                    $this->discardPreparedTarget($source, $target);
                }
            }
            report($error);
            $job->fail('بازیابی روی مقصد کامل نشد. تنظیمات و دسترسی سرور مقصد را بررسی کنید.');
            $job->update(['transfer_context' => null]);
        }
    }

    private function remote(WireGuardInstance|AnyConnectInstance $instance): WireGuardRemote|AnyConnectRemote
    {
        return $instance instanceof WireGuardInstance ? $this->wireguardRemote : $this->anyconnectRemote;
    }

    private function move(VpnOperation $job, $source, $target, array $context): void
    {
        $this->checkReservations($target);
        $job->recordProgress(10, 'بررسی مقصد و آماده‌سازی تنظیمات انتقال.');
        $changedExit = (int) $source->managed_server_id !== (int) $target->managed_server_id;
        $material = $this->material($source, $target);
        if ($changedExit) $this->prepare($target, $material);
        $context['phase'] = 'cutover';
        $job->update(['transfer_context' => $context]);
        $job->recordProgress(45, 'ثبت مصرف نهایی و توقف مسیر قبلی.');
        $state = $this->freeze($source);
        if ($source->ingress_server_id) {
            $swap = $this->swapsRole($source, $target);
            foreach (['foreign' => $source->server, 'iran' => $source->ingress] as $side => $server) {
                try {
                    if ($source instanceof WireGuardInstance) {
                        $this->wireguardRemote->site($source, $side, $swap ? 'remove' : 'disable', $this->wireguard->sitePolicy($source, $side));
                    } else {
                        $this->anyconnectRemote->request($server, $swap ? 'remove_link' : 'stop_link', $this->anyconnect->linkPolicy($source, $side));
                    }
                } catch (RuntimeException $error) {
                    if (!self::sourceConnectionUnavailable($error) || $side !== 'iran'
                        || in_array($server->id, [$target->managed_server_id, $target->ingress_server_id])) throw $error;
                    $context['entry_offline'] = true;
                }
            }
        }
        $context['phase'] = 'importing';
        $job->update(['transfer_context' => $context]);
        $job->recordProgress(65, 'اعمال تنظیمات و آزمایش مسیر جدید.');
        $this->prepare($target, $source instanceof WireGuardInstance ? $state : $material);
        $context['phase'] = 'activating';
        $job->update(['transfer_context' => $context]);
        if ($target->enabled) $this->activate($target);
        DB::transaction(function () use ($job, $source, $target, $context) {
            $source->newQuery()->whereKey($source->id)->lockForUpdate()->firstOrFail()->update($context['settings'] + [
                'last_synced_at' => now(), 'last_error' => null,
                'status' => $target->enabled ? 'ready' : ($target instanceof WireGuardInstance ? 'disabled' : 'stopped'),
            ]);
            $warning = '';
            if ($context['entry_offline'] ?? false) {
                $cleanup = new VpnCleanup($job->service_type, $source->id);
                $cleanup->path($source, $target);
                $warning = $cleanup->save();
            }
            $job->recordProgress(100, $this->completion($source, $target).$warning, 'succeeded');
            $old = $source->ingress ?: $source->server;
            $new = $target->ingress ?: $target->server;
            $job->update(['transfer_context' => $old->id === $new->id ? null : [
                'dns' => ['domains' => [$target->endpoint_host], 'hosts' => [$new->host]],
            ]]);
        });
    }

    private function material($source, $target): array
    {
        if ($source instanceof WireGuardInstance) {
            $check = $this->wireguardRemote->call($target, 'preflight', $this->wireguard->policy($target), [$target->network]);
            if (!in_array($target->network, $check['networks'] ?? [], true)) {
                throw new RuntimeException('شبکهٔ داخلی WireGuard روی مقصد قابل استفاده نیست.');
            }
            $state = $this->wireguardRemote->call($source, 'move_snapshot', $this->wireguard->policy($source));
            if (!hash_equals((string) $source->public_key, $state['public_key'])) throw new RuntimeException('کلید WireGuard مبدأ با پروفایل کاربران یکسان نیست.');
            return $state;
        }
        if ((int) $source->managed_server_id === (int) $target->managed_server_id && $source->certificate_config === $target->certificate_config) return [];
        $config = $target->certificate_config ?? ['mode' => 'existing'];
        if ($source->certificate_config !== $target->certificate_config && in_array($config['mode'], ['content', 'dns'], true)) return $config;
        return ['mode' => 'content'] + $this->anyconnectRemote->request($source->server, 'move_certificate', $this->anyconnect->policy($source));
    }

    private function prepare($target, array $material): void
    {
        if ($target instanceof WireGuardInstance) {
            $policy = array_replace($this->wireguard->policy($target), ['enabled' => false]);
            $this->wireguardRemote->call($target, 'move_prepare', $policy, transfer: $material);
            return;
        }
        $policy = $this->anyconnect->policy($target);
        if ($material) $this->anyconnectRemote->request($target->server, 'prepare_certificate', $policy + ['certificate' => $material]);
        $this->anyconnectRemote->request($target->server, 'move_prepare', $policy, $this->anyconnect->accountPolicies($target->id));
    }

    private function freeze($instance): array
    {
        if ($instance instanceof WireGuardInstance) {
            $state = $this->wireguardRemote->call($instance, 'move_export', $this->wireguard->policy($instance));
            if (!hash_equals((string) $instance->public_key, $state['public_key'])) {
                throw new RuntimeException('هویت WireGuard پس از توقف با فایل دستگاه‌ها همخوانی ندارد.');
            }
            $this->wireguard->ingest($instance, $state);
            return $state;
        }
        $report = $this->anyconnectRemote->request($instance->server, 'move_export', $this->anyconnect->reportPolicy($instance));
        $this->anyconnect->ingest($instance, $report['accounts']);
        return [];
    }

    private function activate($instance): void
    {
        if ($instance instanceof WireGuardInstance) {
            if ($instance->ingress_server_id) $this->wireguard->preparePath($instance, $this->wireguardRemote);
            $result = $this->wireguardRemote->call($instance, 'sync', $this->wireguard->policy($instance));
            if (!$result['running'] || !hash_equals((string) $instance->public_key, $result['public_key'])) {
                throw new RuntimeException('WireGuard روی مقصد با هویت قبلی راه‌اندازی نشد.');
            }
            return;
        }
        if ($instance->ingress_server_id) $this->anyconnect->link($instance, 'install_link', $this->anyconnectRemote);
        $this->anyconnectRemote->request($instance->server, 'install', $this->anyconnect->policy($instance), $this->anyconnect->accountPolicies($instance->id));
        if ($instance->ingress_server_id) $this->anyconnect->link($instance, 'check_link', $this->anyconnectRemote);
    }

    private function stopLink($instance, bool $remove): void
    {
        if ($instance instanceof WireGuardInstance) {
            if (!$remove) {
                $this->wireguard->stopPath($instance, $this->wireguardRemote);
                return;
            }
            $this->wireguard->removePath($instance, $this->wireguardRemote);
        } else {
            $this->anyconnect->link($instance, $remove ? 'remove_link' : 'stop_link', $this->anyconnectRemote);
        }
    }

    private function swapsRole($source, $target): bool
    {
        return (int) $source->managed_server_id === (int) $target->ingress_server_id
            || (int) $source->ingress_server_id === (int) $target->managed_server_id;
    }

    private function restore(VpnOperation $job, $source, $target, array $context): void
    {
        $this->remote($source)->withinBudget(360, function () use ($job, $source, $target, $context) {
            $job->recordProgress(85, 'بازگرداندن مسیر اولیه.');
            if ($context['phase'] !== 'restoring') {
                $active = $context['phase'] === 'activating' ? $target : $source;
                $context['restore_state'] = $this->freeze($active);
                if ($context['phase'] === 'activating' && $target->ingress_server_id) {
                    $this->stopLink($target, $this->swapsRole($source, $target));
                }
                $context['phase'] = 'restoring';
                $job->update(['transfer_context' => $context]);
            }
            $this->prepare($source, $context['restore_state']);
            if ($source->enabled) $this->activate($source);
            $this->discardPreparedTarget($source, $target);
            $job->fail('انتقال کامل نشد. مسیر قبلی بازیابی شد.');
            $job->update(['transfer_context' => null]);
        });
    }

    private function discardPreparedTarget($source, $target): void
    {
        if ((int) $source->managed_server_id === (int) $target->managed_server_id) return;
        try {
            if ($target instanceof WireGuardInstance) $this->wireguardRemote->call($target, 'remove', $this->wireguard->policy($target));
            else $this->anyconnectRemote->request($target->server, 'remove', $this->anyconnect->policy($target));
        } catch (Throwable) {
            // The inactive destination can be reused on a retry.
        }
    }

    private function completion($source, $target): string
    {
        $old = $source->ingress ?: $source->server;
        $new = $target->ingress ?: $target->server;
        return $old?->id === $new->id
            ? 'مسیر جدید فعال شد.'
            : "مقصد جدید {$new->host} آماده است. بررسی کنید دامنهٔ {$target->endpoint_host} و پورت اتصال به مقصد جدید می‌رسند.";
    }

    public function resumeInterrupted(): void
    {
        $operations = VpnOperation::where('action', 'transfer')->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '<', now()->subMinutes(28))->limit(20)->get();
        foreach ($operations as $operation) {
            if (!Cache::add('vpn:transfer:resume:'.$operation->id, true, 1500)) continue;
            if ($operation->service_type === 'openvpn') {
                \App\Jobs\SyncOpenVpn::dispatch($operation->instance_id, true);
            } else {
                TransferVpn::dispatch($operation->id);
            }
        }
    }

    public function markInterrupted(int $id): void
    {
        $job = VpnOperation::find($id);
        if (!$job || !in_array($job->status, ['queued', 'running'], true)) return;
        if (in_array($job->transfer_context['phase'], ['stopping', 'cutover', 'importing', 'activating', 'restoring'], true)) {
            $job->recordProgress($job->progress, 'بازیابی خودکار تکمیل نشد. وضعیت مبدأ و مقصد باید بررسی شود.', 'running');
        } else {
            $job->fail('اجرای انتقال در صف متوقف شد.');
            $job->update(['transfer_context' => null]);
        }
    }
}
