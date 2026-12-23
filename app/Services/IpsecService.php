<?php

namespace App\Services;

use App\Jobs\SyncIpsec;
use App\Models\{IpsecAccount, IpsecInstance, ManagedServer, VpnOperation};
use Illuminate\Support\Facades\{Cache, DB, Schema};
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class IpsecService
{
    public function __construct(private readonly ManagedVpnHost $remote)
    {
    }

    public static function type(?object $user): bool
    {
        return in_array(SubscriptionServiceType::of($user), IpsecInstance::PROTOCOLS, true);
    }

    public static function username(object $user): string
    {
        return AnyConnectService::displayUsername((string) $user->email);
    }

    public function provision(object $user): void
    {
        if (!self::type($user) || empty($user->ipsec_instance_id)) return;
        $password = IpsecAccount::whereKey($user->id)->first()?->password ?? Str::random(4);
        foreach (VpnCountries::ids($user) as $id) {
            IpsecAccount::firstOrCreate(['user_id'=>$user->id, 'instance_id'=>$id], ['password'=>$password]);
        }
        VpnCountries::sync('ipsec', VpnCountries::ids($user));
    }

    public function rotate(object $user, ?string $password = null): void
    {
        if (!self::type($user) || empty($user->ipsec_instance_id)) return;
        $account = IpsecAccount::whereKey($user->id)->where('instance_id', $user->ipsec_instance_id)->lockForUpdate()->first();
        $this->provision($user);
        ($account ?? IpsecAccount::findOrFail($user->id))->update(['password' => $password ?? Str::random(4)]);
    }

    public function credentials(object $user, bool $all = true): ?array
    {
        if (!self::type($user) || empty($user->ipsec_instance_id)) return null;
        $protocol = SubscriptionServiceType::of($user);
        $account = IpsecAccount::whereKey($user->id)->where('instance_id', $user->ipsec_instance_id)->first();
        $instance = $account ? IpsecInstance::find($account->instance_id) : null;
        if (!$instance?->supports($protocol)) return null;

        $countries = $all ? VpnCountries::connections($user,$this) : [];
        $sharedPsk = $countries[0]['psk'] ?? null;
        foreach ($countries as $country) {
            if (($country['psk'] ?? null) !== $sharedPsk) {
                $sharedPsk = null;
                break;
            }
        }
        return ($countries ? ['countries'=>$countries, 'shared_psk'=>$sharedPsk] : []) + [
            'type' => $protocol,
            'active' => $instance->enabled && $instance->last_synced_at !== null
                && in_array($instance->status, ManagedVpnOnline::IPSEC_STATES, true) && !$user->banned
                && SubscriptionValidity::unexpired($user->expired_at) && $user->u + $user->d < $user->transfer_enable,
            'address' => $instance->endpoint_host,
            'remote_id' => $instance->supports('ikev2') ? $instance->endpoint_host : null,
            'username' => self::username($user),
            'password' => $account->password,
            'psk' => $instance->supports('l2tp') ? $instance->psk : null,
            'protocols' => $instance->protocols,
        ];
    }

    public function queue(IpsecInstance $instance, string $action): void
    {
        $status = match ($action) {
            'delete' => 'deleting',
            'disable' => 'stopping',
            default => 'queued',
        };
        $instance->update(['status' => $status, 'last_error' => null]);
        VpnOperation::record('ipsec', $instance->id, $action);
        SyncIpsec::dispatch($instance->id)->afterCommit();
    }

    public function tick(): void
    {
        if (!Schema::hasTable('speedbox_ipsec_instances')) return;
        IpsecInstance::where(fn ($query) => $query->where('enabled', true)->orWhereIn('status', ['stopping', 'stop_failed', 'deleting']))
            ->eachById(fn (IpsecInstance $instance) => SyncIpsec::dispatch($instance->id));
    }

    public function synchronize(int $id): bool
    {
        $lock = Cache::lock('ipsec:sync:'.$id, 1150);
        if (!$lock->get()) return false;
        $instance = $operation = null;
        try {
            $instance = IpsecInstance::with('server')->find($id);
            if (!$instance || VpnOperation::transferPending('ipsec', $id)) return true;
            $operation = VpnOperation::start('ipsec', $id) ?? VpnOperation::where('service_type', 'ipsec')
                ->where('instance_id', $id)->where('status', 'running')->latest('id')->first();
            $deleting = $instance->status === 'deleting';
            if (!$instance->enabled && !$operation && !in_array($instance->status, ['stopping', 'stop_failed', 'deleting'], true)) return true;
            if ($deleting) app(VpnServiceRetirement::class)->assertDeletable('ipsec', $id);
            if (!$instance->server) throw new RuntimeException('سرور خروجی IPsec در دسترس نیست.');
            $base = ['owner' => $instance->owner_id];
            $readCounters = function () use ($instance, $base, $operation) {
                $operation?->recordProgress(25, 'دریافت شمارنده‌های مصرف IPsec.');
                $report = $this->remote->request('ipsec', $instance->server, 'report', $base);
                $this->ingest($instance, $report['accounts'] ?? throw new RuntimeException('Missing IPsec counters.'));
            };
            if ($deleting) {
                $cleanup = new VpnCleanup('ipsec', $id);
                // Stop PPP and IKE before collecting the final RADIUS deltas.
                $cleanup->host($instance->server, $base, before: fn () => $this->stopHost($instance));
                DB::transaction(function () use ($instance, $id, $cleanup, $operation) {
                    IpsecInstance::whereKey($id)->lockForUpdate()->firstOrFail();
                    app(VpnServiceRetirement::class)->retire('ipsec', $id);
                    $instance->delete();
                    $warning = $cleanup->save();
                    $operation?->recordProgress(100, 'IPsec از پنل حذف شد.'.$warning, 'succeeded');
                }, 3);
                return true;
            } elseif ($instance->enabled) {
                $readCounters();
                $operation?->recordProgress(60, 'اعمال تنظیمات اتصال و سیاست حساب‌ها.');
                $this->applyHost($instance);
                $instance->update(['status' => 'ready', 'last_error' => null, 'last_synced_at' => now()]);
            } else {
                $this->stopHost($instance);
                $instance->update(['status' => 'stopped', 'last_error' => null]);
            }
            $operation?->recordProgress(100, 'عملیات IPsec تکمیل شد.', 'succeeded');
        } catch (Throwable $error) {
            $message = $error instanceof \DomainException ? $error->getMessage()
                : 'اعمال تنظیمات IPsec ناموفق بود. وضعیت سرور، گواهی و پورت‌های سرویس را بررسی کنید.';
            $operation?->fail($message);
            if ($instance) {
                $status = match ($instance->status) {
                    'deleting' => 'delete_failed',
                    'stopping', 'stop_failed' => 'stop_failed',
                    default => 'failed',
                };
                $instance->update(['status' => $status, 'last_error' => $message]);
            }
            report($error);
        } finally {
            $lock->release();
        }
        return true;
    }

    public function applyHost(IpsecInstance $instance, bool $recovery = false): void
    {
        if ($instance->supports('l2tp') && !preg_match('/^[0-9]{6}$/D', (string) $instance->psk)) {
            $instance->psk = (string) random_int(100000, 999999);
        }
        $policy = ['owner' => $instance->owner_id] + $this->policy($instance, $recovery);
        $result = $this->remote->request('ipsec', $instance->server, 'apply', $policy);
        $material = $policy['ikev2']['certificate'] ?? $result['certificate'] ?? null;
        if ($material) $instance->recovery_certificate = ['domain' => $instance->endpoint_host] + $material;
        if ($instance->isDirty(['recovery_certificate', 'psk']) && !$recovery) $instance->save();
    }

    public function stopHost(IpsecInstance $instance): void
    {
        $base = ['owner' => $instance->owner_id];
        $stopped = $this->remote->request('ipsec', $instance->server, 'stop', $base);
        if (($stopped['stopped'] ?? false) !== true) throw new RuntimeException('IPsec shutdown not confirmed.');
        $this->ingest($instance, $stopped['accounts'] ?? throw new RuntimeException('Missing final IPsec counters.'));
    }

    private function policy(IpsecInstance $instance, bool $recovery = false): array
    {
        $dns = $instance->dns;
        $policy = ['radius_secret' => $instance->radius_secret, 'policy_version' => 2, 'accounts' => []];
        if ($instance->supports('ikev2')) {
            $policy['ikev2'] = ['dns' => $dns, 'hostname' => $instance->endpoint_host,
                'network' => $instance->ike_network];
            if ($instance->certificate_config || $instance->recovery_certificate) {
                $policy['ikev2']['certificate'] = $this->certificate($instance, $recovery);
            }
        }
        if ($instance->supports('l2tp')) {
            $policy['l2tp'] = ['dns' => $dns, 'psk' => $instance->psk,
                'network' => $instance->l2tp_network, 'sa_relay' => true];
        }
        $accounts = $instance->accounts()->join('v2_user as u', 'u.id', '=', 'speedbox_ipsec_accounts.user_id')
            ->tap(fn ($q) => VpnCountries::scope($q,'u.ipsec_instance_id',(int)$instance->id))->whereIn('u.service_type', IpsecInstance::PROTOCOLS)
            ->orderBy('u.id')->select('speedbox_ipsec_accounts.*', 'u.email', 'u.transfer_enable',
                'u.u', 'u.d', 'u.expired_at', 'u.banned', 'u.device_limit', 'u.speed_limit', 'u.vpn_countries', 'u.service_type');
        $activity = new VpnCountryActivity('ipsec',(int)$instance->id);
        foreach ($accounts->cursor() as $account) {
            $shared = $activity->forAccount($account);
            $policy['accounts'][] = [
                'id' => (int) $account->user_id, 'protocols' => $instance->protocols, 'username' => self::username($account),
                'hash' => hash('md4', mb_convert_encoding($account->password, 'UTF-16LE', 'UTF-8')),
                'quota' => $shared['bytes'] ?? max(0, (int) $account->transfer_enable - (int) $account->u - (int) $account->d),
                'expires' => (int) $account->expired_at ?: null, 'banned' => (bool) $account->banned || !empty($shared['full']),
                'limit' => $shared['connections'] ?? (int) $account->device_limit, 'up' => (int) $account->uploaded, 'down' => (int) $account->downloaded,
                ...VpnCountryActivity::speedFields($account, $shared),
            ];
        }
        $activity->finish();
        return $policy;
    }

    private function certificate(IpsecInstance $instance, bool $recovery): ?array
    {
        $domain = $instance->endpoint_host;
        $settings = $instance->certificate_config;
        $stored = $instance->recovery_certificate;
        $issuer = $instance->server;

        if (($settings['mode'] ?? null) === 'http') {
            $backup = ManagedServiceCertificate::backup($stored, $domain);
            $expires = $backup ? (openssl_x509_parse($backup['cert_content'])['validTo_time_t'] ?? 0) : 0;
            if ($backup && ($recovery || $expires > now()->addDays(30)->timestamp)) {
                return $backup;
            }

            // Resolve the ACME challenge responder only when a certificate is needed.
            $addresses = gethostbynamel($domain) ?: [];
            if (!in_array($issuer->host, $addresses, true)) {
                $issuer = ManagedServer::whereIn('host', $addresses)->where('status', '!=', 'removing')
                    ->orderBy('id')->first() ?? $issuer;
            }
        }

        return app(ManagedServiceCertificate::class)->withBackup(
            $issuer, $instance->owner_id, $domain, $settings, $stored, $recovery, keyType: 'rsa2048'
        );
    }

    private const FINAL_USAGE = 'speedbox_ipsec_final_usage';

    // The caller owns the user lock. Credentials are never copied into the settlement table.
    public static function retireAccount(int $id): void
    {
        $rows = DB::table('speedbox_ipsec_accounts')->where('user_id', $id)->lockForUpdate()
            ->get(['instance_id','user_id','uploaded','downloaded']);
        if ($rows->isEmpty()) return;
        DB::table(self::FINAL_USAGE)->insert($rows->map(fn ($row) => (array)$row)->all());
        DB::table('speedbox_ipsec_accounts')->where('user_id', $id)->delete();
        VpnCountries::sync('ipsec',$rows->pluck('instance_id')->all());
    }

    private static function cases(string $key, array $rows, array $columns): array
    {
        $changes = [];
        foreach ($columns as $column) {
            $sql = 'CASE '.$key;
            foreach ($rows as $id => $values) $sql .= ' WHEN '.(int)$id.' THEN '.(int)$values[$column];
            $changes[$column] = DB::raw($sql.' ELSE '.$column.' END');
        }
        return $changes;
    }

    private function settleRemoved(int $instanceId, array $extra): void
    {
        if (!Schema::hasTable(self::FINAL_USAGE)) return;
        // Gateways retain historical totals. Only visit unsettled accounts.
        DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)->select('user_id')
            ->chunkById(200, function ($keys) use ($instanceId, $extra) {
                DB::transaction(function () use ($instanceId, $keys, $extra) {
                    $rows = DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)
                        ->whereIn('user_id', $keys->pluck('user_id'))->orderBy('user_id')->lockForUpdate()->get();
                    $daily = new DailyUserTraffic();
                    $updates = $done = [];
                    $now = time();
                    foreach ($rows as $row) {
                        $event = $extra[$row->user_id] ?? null;
                        if (!$event) continue;
                        $up = max(0, $event['up'] - $row->uploaded);
                        $down = max(0, $event['down'] - $row->downloaded);
                        $daily->add((int)$row->user_id, $up, $down);
                        $confirmed = ($event['detached'] ?? false) === true && !$event['online']
                            ? (($up || $down) ? $now : ($row->confirmed_at ?: $now)) : 0;
                        if ($confirmed && $confirmed <= $now - 86400) $done[] = $row->user_id;
                        elseif ($up || $down || $confirmed != $row->confirmed_at) {
                            $updates[$row->user_id] = ['uploaded'=>$row->uploaded + $up,
                                'downloaded'=>$row->downloaded + $down, 'confirmed_at'=>$confirmed];
                        }
                    }
                    if ($done) DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)->whereIn('user_id', $done)->delete();
                    if ($updates) DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)
                        ->whereIn('user_id', array_keys($updates))->update(self::cases('user_id', $updates, ['uploaded','downloaded','confirmed_at']));
                    $daily->flush($now);
                }, 3);
            }, 'user_id');
    }

    private function ingest(IpsecInstance $instance, array $report): void
    {
        // A single gateway lock serializes sync and transfer. Validate the whole
        // snapshot before any changes. Recheck deltas under account locks.
        foreach ($report as $id => $stats) {
            if (!is_int($id) || $id < 1 || !is_array($stats)) throw new RuntimeException('Invalid IPsec report.');
            foreach (['up', 'down', 'online'] as $field) {
                if (!is_int($stats[$field] ?? null) || $stats[$field] < 0) throw new RuntimeException('Invalid IPsec counters.');
            }
        }
        $accounts = DB::table('speedbox_ipsec_accounts')->where('instance_id', $instance->id)
            ->orderBy('user_id')->get(['user_id', 'uploaded', 'downloaded']);
        $extra = $report;
        $changed = [];
        foreach ($accounts as $account) {
            $id = (int) $account->user_id;
            unset($extra[$id]);
            $stats = $report[$id] ?? ['up'=>0, 'down'=>0];
            if ($stats['up'] < $account->uploaded || $stats['down'] < $account->downloaded) {
                throw new RuntimeException('شمارندهٔ ترافیک IPsec به عقب برگشته است.');
            }
            if ($stats['up'] != $account->uploaded || $stats['down'] != $account->downloaded) $changed[] = $id;
        }
        // Only the lightweight poll owns presence. A delayed full report must
        // never overwrite a newer Stop or a reconnect.
        foreach (array_chunk($changed, 200) as $ids) {
            DB::transaction(function () use ($instance, $ids, $report) {
                $users = DB::table('v2_user')
                    ->whereIn('service_type', IpsecInstance::PROTOCOLS)->whereIn('id', $ids)
                    ->orderBy('id')->lockForUpdate()->get(['id','u','d'])->keyBy('id');
                $rows = IpsecAccount::where('instance_id', $instance->id)->whereIn('user_id', $ids)
                    ->orderBy('user_id')->lockForUpdate()->get(['user_id','uploaded','downloaded']);
                $daily = new DailyUserTraffic();
                $balances = $samples = [];
                $now = time();
                foreach ($rows as $account) {
                    $id = $account->user_id;
                    if (!$user = $users->get($id)) continue;
                    $up = $report[$id]['up'];
                    $down = $report[$id]['down'];
                    $deltaUp = $up - $account->uploaded;
                    $deltaDown = $down - $account->downloaded;
                    if ($deltaUp < 0 || $deltaDown < 0) throw new RuntimeException('شمارندهٔ ترافیک IPsec به عقب برگشته است.');
                    if (!$deltaUp && !$deltaDown) continue;
                    $samples[$id] = ['uploaded'=>$up, 'downloaded'=>$down];
                    $balances[$id] = ['u'=>$user->u + $deltaUp, 'd'=>$user->d + $deltaDown];
                    $daily->add((int) $id, $deltaUp, $deltaDown);
                }
                if ($samples) IpsecAccount::where('instance_id', $instance->id)->whereIn('user_id', array_keys($samples))
                    ->update(self::cases('user_id', $samples, ['uploaded','downloaded']));
                if ($balances) DB::table('v2_user')->whereIn('id', array_keys($balances))
                    ->update(self::cases('id', $balances, ['u','d']) + ['t'=>$now, 'updated_at'=>$now]);
                $daily->flush($now);
            }, 3);
        }
        if ($extra) $this->settleRemoved((int)$instance->id, $extra);
        // Timed reservations may become due even with no new traffic.
        $due = DB::table('speedbox_subscription_reservations as r')
            ->join('v2_user as u', 'u.id', '=', 'r.reserved_user_id')
            ->tap(fn ($q) => VpnCountries::scope($q,'u.ipsec_instance_id',(int)$instance->id))->whereIn('u.service_type', IpsecInstance::PROTOCOLS)
            ->where('r.state', 'reserved')->where('u.banned', 0)
            ->where(fn ($q) => $q->whereBetween('u.expired_at', [1,time()])
                ->orWhere(fn ($a) => $a->where('r.trigger_on_quota', 1)->whereRaw('(u.u + u.d) >= u.transfer_enable')))
            ->pluck('u.id');
        foreach ($due as $id) {
            try {
                app(SubscriptionReservationService::class)->activateIfDue((int) $id);
            } catch (\DomainException|\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                DB::table('speedbox_subscription_reservations')->where('reserved_user_id', $id)
                    ->update(['last_error'=>mb_substr($error->getMessage(),0,1000)]);
            }
        }
    }
}
