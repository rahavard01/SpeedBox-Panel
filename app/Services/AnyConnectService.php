<?php

namespace App\Services;

use App\Jobs\SyncAnyConnect;
use App\Models\{AnyConnectAccount, AnyConnectInstance, VpnOperation};
use Illuminate\Support\Facades\{Cache, DB};
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class AnyConnectService
{
    public function __construct(private readonly AnyConnectRemote $remote)
    {
    }

    public function provision(object $user): void
    {
        $password = Str::random(4);
        $hash = password_hash($password, PASSWORD_BCRYPT);
        foreach (VpnCountries::ids($user) as $id) {
            AnyConnectAccount::create([
                'user_id' => $user->id, 'instance_id' => $id,
                'password' => $password, 'password_hash' => $hash,
            ]);
        }
        VpnCountries::sync('anyconnect', VpnCountries::ids($user));
    }

    public function rotate(object $user, string $password): void
    {
        AnyConnectAccount::whereKey($user->id)->firstOrFail()->update([
            'password' => $password, 'password_hash' => password_hash($password, PASSWORD_BCRYPT),
        ]);
        self::queue($user);
    }

    public static function queue(object $user): void
    {
        if (SubscriptionServiceType::of($user) !== 'anyconnect' || !$user->anyconnect_instance_id) return;
        $account = AnyConnectAccount::whereKey($user->id)->where('instance_id', $user->anyconnect_instance_id)->first();
        if (!$account) {
            if (app(SubscriptionReservationService::class)->ended($user)) return;
            app(self::class)->provision($user);
            return;
        }
        VpnCountries::sync('anyconnect', VpnCountries::ids($user));
    }

    public function credentials(object $user, bool $all = true): array
    {
        $account = AnyConnectAccount::whereKey($user->id)->where('instance_id', $user->anyconnect_instance_id)->firstOrFail();
        $instance = AnyConnectInstance::findOrFail($account->instance_id);
        $countries = $all ? VpnCountries::connections($user,$this) : [];
        return ($countries ? ['countries'=>$countries] : []) + [
            'address' => $instance->address(),
            'username' => $this->loginAliases((int) $account->instance_id)[(int) $user->id],
            'password' => $account->password,
        ];
    }

    public function tick(): void
    {
        AnyConnectInstance::query()->where(fn ($query) => $query->where('enabled', true)
            ->orWhereIn('status', ['stopping', 'deleting']))->orderBy('id')->pluck('id')
            ->each(fn ($id) => SyncAnyConnect::dispatch((int) $id));
    }

    public function assertUnused(int $id): void
    {
        app(VpnServiceRetirement::class)->assertDeletable('anyconnect', $id);
    }

    public function sync(int $id): void
    {
        $lock = Cache::lock('anyconnect:sync:'.$id, 1230);
        if (!$lock->get()) return;

        $instance = null;
        try {
            $instance = AnyConnectInstance::with(['server', 'ingress'])->find($id);
            if (!$instance || VpnOperation::transferPending('anyconnect', $id) || (!$instance->enabled && !in_array($instance->status, ['stopping', 'deleting'], true))) return;
            $operation = VpnOperation::start('anyconnect', $id);
            $deleting = !$instance->enabled && $instance->status === 'deleting';
            if (!$instance->server && !$deleting) throw new RuntimeException('سرور AnyConnect یافت نشد.');

            $policy = $this->policy($instance);
            if (!$instance->enabled) {
                $delete = $instance->status === 'deleting';
                if ($delete) $this->assertUnused($id);
                $operation?->recordProgress(25, $delete ? 'حذف سرویس از سرور خروجی.' : 'توقف سرویس روی سرور خروجی.');
                if ($delete) {
                    $cleanup = new VpnCleanup('anyconnect', $id);
                    $cleanup->path($instance);
                    DB::transaction(function () use ($instance, $cleanup, $operation) {
                        $row = AnyConnectInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
                        $this->assertUnused($row->id);
                        app(VpnServiceRetirement::class)->retire('anyconnect', (int) $row->id);
                        $row->delete();
                        $warning = $cleanup->save();
                        $operation?->recordProgress(100, 'سرویس از پنل حذف شد.'.$warning, 'succeeded');
                    });
                    return;
                } else {
                    $this->remote->request($instance->server, 'stop', $policy);
                    $operation?->recordProgress(60, 'اعمال تغییر روی مسیر اتصال.');
                    $this->link($instance, 'stop_link');
                    $instance->update(['status' => 'stopped', 'last_error' => null]);
                }
                $operation?->recordProgress(100, 'عملیات با موفقیت تکمیل شد.', 'succeeded');
                return;
            }

            $install = $instance->status !== 'ready';
            if ($install && $instance->last_synced_at && $operation) {
                $this->remote->request($instance->server, 'report', $policy);
            }
            $operation?->recordProgress(15, 'بررسی و آماده‌سازی گواهی دامنه.');
            $certificateError = app(AnyConnectCertificate::class)->prepare($instance, $policy);
            if ($certificateError && $install) throw new RuntimeException($certificateError);
            if ($install) {
                $operation?->recordProgress(35, 'آماده‌سازی مسیر اتصال.');
                $this->link($instance, 'install_link');
                $operation?->recordProgress(50, 'نصب AnyConnect روی سرور خروجی.');
                $this->remote->request($instance->server, 'install', $policy, $this->accountPolicies($id));
            }
            $operation?->recordProgress(65, 'دریافت وضعیت و اطلاعات مصرف اکانت‌ها.');
            $report = $this->remote->request($instance->server, 'report', $this->reportPolicy($instance));
            if (!is_array($report['accounts'] ?? null)) throw new RuntimeException('گزارش مصرف AnyConnect معتبر نیست.');
            $this->ingest($instance, $report['accounts']);
            $operation?->recordProgress(80, 'همگام‌سازی تنظیمات و اکانت‌ها.');
            $this->remote->request($instance->server, 'sync', $policy, $this->accountPolicies($id));
            $operation?->recordProgress(90, 'بررسی مسیر اتصال.');
            $this->link($instance, 'check_link');
            if (!$certificateError && Cache::add('anyconnect:certificate-backup:'.$id, true, 43200)) {
                try {
                    $material = $this->remote->request($instance->server, 'move_certificate', $policy);
                    if (!empty($material['cert_content']) && !empty($material['key_content'])) {
                        $instance->update(['recovery_certificate' => ['domain' => $instance->endpoint_host] + $material]);
                    }
                } catch (Throwable) {
                    Cache::put('anyconnect:certificate-backup:'.$id, true, 600);
                }
            }
            AnyConnectInstance::whereKey($id)->where('enabled', true)
                ->update(['status' => 'ready', 'last_synced_at' => now(), 'last_error' => $certificateError]);
            $operation?->recordProgress(100, $certificateError
                ? 'همگام‌سازی تکمیل شد. هشدار گواهی: '.mb_substr($certificateError, 0, 800)
                : 'عملیات با موفقیت تکمیل شد.', 'succeeded');
        } catch (Throwable $error) {
            if (isset($instance, $operation) && $instance->enabled && $instance->last_synced_at && VpnTransferService::sourceStateMissing($error)) {
                try {
                    app(VpnTransferService::class)->queueMissingSourceRecovery($operation, $instance);
                    return;
                } catch (Throwable $recoveryError) {
                    $error = $recoveryError;
                }
            }
            if (isset($operation)) $operation->fail($error->getMessage());
            if ($instance) {
                $changes = ['last_error' => mb_substr($error->getMessage(), 0, 800)];
                if ($instance->enabled) $changes['status'] = 'failed';
                AnyConnectInstance::whereKey($id)->where('enabled', $instance->enabled)->update($changes);
            }
            throw $error;
        } finally {
            $lock->release();
        }
    }

    public function policy(AnyConnectInstance $instance): array
    {
        return [
            'id' => $instance->id, 'owner' => $instance->owner_id,
            'endpoint' => $instance->endpoint_host, 'listen_port' => (int) $instance->listen_port,
            'endpoint_port' => (int) $instance->endpoint_port, 'dns' => $instance->dns,
            'network' => $instance->network, 'mtu' => (int) $instance->mtu,
            'tunneled' => (bool) $instance->ingress_server_id, 'link_network' => $instance->link_network,
            'radius_secret' => $instance->radius_secret,
        ];
    }

    public function link(AnyConnectInstance $instance, string $action, ?AnyConnectRemote $remote = null): void
    {
        if (!$instance->ingress_server_id) return;
        if (!$instance->ingress || !$instance->link_keys) throw new RuntimeException('مسیر تونل AnyConnect کامل نیست.');
        $servers = $action === 'check_link' ? ['iran' => $instance->ingress]
            : ['foreign' => $instance->server, 'iran' => $instance->ingress];
        foreach ($servers as $side => $server) {
            ($remote ?? $this->remote)->request($server, $action, $this->linkPolicy($instance, $side));
        }
    }

    public function linkPolicy(AnyConnectInstance $instance, string $side): array
    {
        $peer = $side === 'iran' ? 'foreign' : 'iran';
        $policy = $this->policy($instance);
        unset($policy['radius_secret']);
        return $policy + [
            'side' => $side, 'foreign_host' => $instance->server->host,
            'link_port' => (int) $instance->link_port, 'link_private' => $instance->link_keys[$side]['private'],
            'link_public' => $instance->link_keys[$side]['public'], 'link_peer' => $instance->link_keys[$peer]['public'],
        ];
    }

    public static function displayUsername(string $email): string
    {
        return str_replace('@', '-', preg_replace('/\.com$/i', '', $email));
    }

    private function loginAliases(int $instanceId): array
    {
        $emails = DB::table('v2_user as u')->join('speedbox_anyconnect_accounts as ac', 'ac.user_id', '=', 'u.id')
            ->where('ac.instance_id', $instanceId)->where('u.service_type', 'anyconnect')
            ->tap(fn ($q) => VpnCountries::scope($q,'u.anyconnect_instance_id',$instanceId))
            ->orderBy('u.id')->pluck('u.email', 'u.id');
        $aliases = $emails->map(fn ($email) => self::displayUsername($email))->all();
        $counts = array_count_values($aliases);
        $reserved = array_fill_keys($aliases, true);
        foreach ($aliases as $id => $name) {
            if ($counts[$name] === 1) continue;
            $candidate = $name.'-'.$id;
            while (isset($reserved[$candidate])) $candidate .= '-'.$id;
            $aliases[$id] = $candidate;
            $reserved[$candidate] = true;
        }
        return $aliases;
    }

    public function pollOnline(): void
    {
        AnyConnectInstance::where('enabled', true)->where('status', 'ready')->pluck('id')
            ->each(fn ($id) => \App\Jobs\PollAnyConnectOnline::dispatch((int) $id));
    }

    public function refreshOnline(int $id): void
    {
        $lock = Cache::lock('anyconnect:sync:'.$id, 60);
        if (!$lock->get()) return;
        try {
            $instance = AnyConnectInstance::with('server')->whereKey($id)->where('enabled', true)->where('status', 'ready')->first();
            if (!$instance?->server || VpnOperation::transferPending('anyconnect', $id)) return;
            $started = time();
            $counts = $this->remote->request($instance->server, 'report_online', $this->policy($instance))['online'] ?? null;
            if (!is_array($counts)) throw new RuntimeException('گزارش نشست‌های AnyConnect معتبر نیست.');
            foreach ($counts as $userId => $count) {
                if (!is_int($userId) || $userId < 1 || !is_int($count) || $count < 0) {
                    throw new RuntimeException('گزارش نشست‌های AnyConnect معتبر نیست.');
                }
            }
            DB::transaction(function () use ($id, $counts) {
                $accounts = AnyConnectAccount::where('instance_id', $id);
                $groups = [];
                foreach ($counts as $userId => $count) {
                    if (is_int($count) && $count > 0) $groups[$count][] = (int) $userId;
                }
                $online = array_merge([], ...array_values($groups));
                (clone $accounts)->where('online', '>', 0)->whereIntegerNotInRaw('user_id', $online)->update(['online' => 0]);
                foreach ($groups as $count => $ids) {
                    (clone $accounts)->whereIntegerInRaw('user_id', $ids)->where('online', '!=', $count)->update(['online' => $count]);
                }
                AnyConnectInstance::whereKey($id)->update(['last_synced_at' => now()]);
            });
            VpnCountryActivity::observe('anyconnect', $id, $counts, $started);
        } finally {
            $lock->release();
        }
    }

    public function accountPolicies(int $instanceId): array
    {
        $aliases = $this->loginAliases($instanceId);
        $activity = new VpnCountryActivity('anyconnect',$instanceId);
        $policies = DB::table('speedbox_anyconnect_accounts as ac')->join('v2_user as u', 'u.id', '=', 'ac.user_id')
            ->where('ac.instance_id', $instanceId)->where('u.service_type', 'anyconnect')
            ->tap(fn ($q) => VpnCountries::scope($q,'u.anyconnect_instance_id',$instanceId))
            ->orderBy('ac.user_id')->get(['ac.user_id', 'ac.password_hash', 'ac.uploaded', 'ac.downloaded',
                'u.email', 'u.banned', 'u.expired_at', 'u.u', 'u.d', 'u.transfer_enable', 'u.device_limit', 'u.speed_limit', 'u.vpn_countries', 'u.service_type'])
            ->map(function ($row) use ($activity, $aliases) {
                $shared = $activity->forAccount($row);
                $used = (int)$row->u + (int)$row->d;
                return [
                    'id' => (int) $row->user_id, 'username' => $row->email, 'login' => $aliases[$row->user_id], 'hash' => $row->password_hash,
                    'uploaded' => (int) $row->uploaded, 'downloaded' => (int) $row->downloaded,
                    'quota' => $shared ? min((int)$row->transfer_enable,$used+$shared['bytes']) : (int)$row->transfer_enable, 'used' => $used,
                    'expires' => SubscriptionValidity::hasExpiry($row->expired_at) ? (int) $row->expired_at : null,
                    'banned' => (bool) $row->banned || !empty($shared['full']),
                    'connections' => $shared['connections'] ?? (int) $row->device_limit,
                    ...VpnCountryActivity::speedFields($row, $shared),
                ];
            })->all();
        $activity->finish();
        return $policies;
    }

    private const FINAL_USAGE = 'speedbox_anyconnect_final_usage';

    // The caller owns the user lock. Credentials are never copied into the settlement table.
    public static function retireAccount(int $id): void
    {
        $rows = DB::table('speedbox_anyconnect_accounts')->where('user_id', $id)->lockForUpdate()
            ->get(['instance_id','user_id','uploaded','downloaded']);
        if ($rows->isEmpty()) return;
        DB::table(self::FINAL_USAGE)->insert($rows->map(fn ($row) => (array)$row)->all());
        DB::table('speedbox_anyconnect_accounts')->where('user_id', $id)->delete();
        VpnCountries::sync('anyconnect',$rows->pluck('instance_id')->all());
    }

    public function reportPolicy(AnyConnectInstance $instance): array
    {
        $policy = $this->policy($instance);
        if (DB::getSchemaBuilder()->hasTable(self::FINAL_USAGE)) {
            $policy['retired_ids'] = DB::table(self::FINAL_USAGE)->where('instance_id', $instance->id)
                ->pluck('user_id')->map(fn ($id) => (int)$id)->all();
        }
        return $policy;
    }

    public function ingest(AnyConnectInstance $instance, array $report): void
    {
        foreach ($report as $id => $entry) {
            if (!is_int($id) || $id <= 0 || !is_array($entry)) throw new RuntimeException('گزارش AnyConnect نامعتبر است.');
            foreach (['uploaded','downloaded','online'] as $key) {
                if (!is_int($entry[$key] ?? null) || $entry[$key] < 0) throw new RuntimeException('شمارندهٔ AnyConnect معتبر نیست.');
            }
        }
        $accounts = DB::table('speedbox_anyconnect_accounts as ac')
            ->leftJoin('speedbox_subscription_reservations as r', 'r.reserved_user_id', '=', 'ac.user_id')
            ->where('ac.instance_id', $instance->id)->orderBy('ac.user_id')
            ->get(['ac.user_id', 'ac.uploaded', 'ac.downloaded', 'ac.online', 'r.reserved_user_id']);
        $pending = [];
        $extra = $report;
        foreach ($accounts as $previous) {
            $id = (int)$previous->user_id;
            unset($extra[$id]);
            $entry = $report[$id] ?? null;
            if (!$entry && !(int)$previous->online && !$previous->reserved_user_id) continue;
            if ($entry) {
                self::checkCounters($previous, $entry);
                if (!$previous->reserved_user_id && $entry['uploaded'] == $previous->uploaded
                    && $entry['downloaded'] == $previous->downloaded && $entry['online'] == $previous->online) continue;
            }
            $pending[] = $id;
        }
        foreach (array_chunk($pending, 100) as $ids) {
            DB::transaction(function () use ($instance, $ids, $report) {
                // Always acquire user locks first in numeric order, including during retries.
                $users = DB::table('v2_user')->whereIn('id', $ids)->where('service_type', 'anyconnect')
                    ->orderBy('id')->lockForUpdate()
                    ->get(['id','u','d','expired_at','transfer_enable'])->keyBy('id');
                $rows = DB::table('speedbox_anyconnect_accounts')->where('instance_id', $instance->id)
                    ->whereIn('user_id', $ids)->orderBy('user_id')->lockForUpdate()->get();
                $daily = new DailyUserTraffic();
                $balances = $samples = $due = [];
                $now = time();
                foreach ($rows as $row) {
                    $id = (int)$row->user_id;
                    if (!$user = $users->get($id)) continue;
                    $entry = $report[$id] ?? ['uploaded'=>(int)$row->uploaded,'downloaded'=>(int)$row->downloaded,'online'=>0];
                    self::checkCounters($row, $entry);
                    $up = $entry['uploaded'] - (int)$row->uploaded;
                    $down = $entry['downloaded'] - (int)$row->downloaded;
                    if ($up || $down || $entry['online'] != $row->online) $samples[$id] = $entry;
                    if ($up || $down) {
                        $user->u += $up;
                        $user->d += $down;
                        $balances[$id] = ['u'=>$user->u,'d'=>$user->d];
                        $daily->add($id, $up, $down);
                    }
                    if (!SubscriptionValidity::unexpired($user->expired_at, $now)
                        || ($user->transfer_enable > 0 && $user->u + $user->d >= $user->transfer_enable)) $due[] = $id;
                }
                if ($samples) DB::table('speedbox_anyconnect_accounts')->where('instance_id', $instance->id)
                    ->whereIn('user_id', array_keys($samples))->update(self::cases('user_id', $samples, ['uploaded','downloaded','online']));
                if ($balances) DB::table('v2_user')->whereIn('id', array_keys($balances))
                    ->update(self::cases('id', $balances, ['u','d']) + ['t'=>$now,'updated_at'=>$now]);
                $daily->flush($now);
                if ($due) {
                    $reserved = DB::table('speedbox_subscription_reservations')->whereIn('reserved_user_id', $due)
                        ->orderBy('reserved_user_id')->lockForUpdate()->pluck('reserved_user_id');
                    foreach ($reserved as $id) app(SubscriptionReservationService::class)->activateIfDue((int)$id);
                }
            }, 3);
        }
        if ($extra) $this->settleRemoved((int)$instance->id, $extra);
    }

    private static function checkCounters(object $row, array $entry): void
    {
        if ($entry['uploaded'] < $row->uploaded || $entry['downloaded'] < $row->downloaded) {
            throw new RuntimeException('شمارندهٔ مصرف AnyConnect کاهش یافته است؛ پایگاه دادهٔ حسابداری سرور را بررسی کنید.');
        }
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
        if (!DB::getSchemaBuilder()->hasTable(self::FINAL_USAGE)) return;
        foreach (array_chunk($extra, 100, true) as $batch) {
            DB::transaction(function () use ($instanceId, $batch) {
                $rows = DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)
                    ->whereIn('user_id', array_keys($batch))->orderBy('user_id')->lockForUpdate()->get();
                $daily = new DailyUserTraffic();
                foreach ($rows as $row) {
                    $event = $batch[$row->user_id];
                    $up = max(0, $event['uploaded'] - $row->uploaded);
                    $down = max(0, $event['downloaded'] - $row->downloaded);
                    $daily->add((int)$row->user_id, $up, $down);
                    $item = DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId)->where('user_id', $row->user_id);
                    // Keep the watermark for a day after confirmed revocation, extending
                    // the window when delayed RADIUS accounting arrives. Outages never ack.
                    $confirmed = ($event['detached'] ?? false) === true && !$event['online']
                        ? (($up || $down) ? time() : ($row->confirmed_at ?? time())) : null;
                    if ($confirmed && $confirmed <= time() - 86400) $item->delete();
                    elseif ($up || $down || $confirmed != $row->confirmed_at) {
                        $item->update(['uploaded'=>$row->uploaded + $up,'downloaded'=>$row->downloaded + $down,'confirmed_at'=>$confirmed]);
                    }
                }
                $daily->flush();
            }, 3);
        }
    }
}
