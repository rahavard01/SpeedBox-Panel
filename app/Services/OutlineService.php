<?php

namespace App\Services;

use App\Jobs\SyncOutline;
use App\Models\{OutlineInstance, OutlineProfile, VpnOperation};
use App\Utils\Helper;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Cache, DB, Schema};
use RuntimeException;
use Throwable;

final class OutlineService
{
    private const FINAL_USAGE = 'speedbox_outline_final_usage';
    private const METHOD = 'chacha20-ietf-poly1305';

    public function __construct(private readonly ManagedVpnHost $remote)
    {
    }

    public static function eligible(object $user): bool
    {
        return SubscriptionServiceType::of($user) === 'outline' && !$user->banned &&
            SubscriptionValidity::unexpired($user->expired_at) && $user->u + $user->d < $user->transfer_enable;
    }

    public static function deviceLimit(object $user): int
    {
        return max(1, min(16, (int) $user->device_limit));
    }

    /** Called inside account creation, or after the account changes plans. */
    public function provision(object $user): void
    {
        $instance = (int) $user->outline_instance_id;
        if (!$instance) return;
        $devices = OutlineProfile::where('user_id', $user->id)->where('instance_id', $instance)->pluck('device')->all();
        foreach (array_diff(range(1, self::deviceLimit($user)), $devices) as $device) {
            OutlineProfile::create(['user_id' => $user->id, 'instance_id' => $instance, 'device' => $device,
                'identity' => bin2hex(random_bytes(16)), 'secret' => bin2hex(random_bytes(24))]);
        }
        SyncOutline::dispatch($instance)->afterCommit();
    }

    // The caller holds the user lock. Never retain the secret or subscription token.
    public static function retireAccount(int $userId): void
    {
        $keys = DB::table('speedbox_outline_profiles')->where('user_id', $userId)->orderBy('device')
            ->lockForUpdate()->get(['id','identity','user_id','instance_id','uploaded','downloaded']);
        if ($keys->isEmpty()) return;
        DB::table(self::FINAL_USAGE)->insert($keys->map(fn ($row) => (array)$row)->all());
        DB::table('speedbox_outline_profiles')->where('user_id', $userId)->delete();
        foreach ($keys->pluck('instance_id')->unique() as $id) SyncOutline::dispatch((int)$id)->afterCommit();
    }

    public function credentials(object $user): Collection
    {
        if (!self::eligible($user) || !$user->outline_instance_id) return collect();
        $instance = OutlineInstance::find($user->outline_instance_id);
        if (!$instance?->servesExisting()) return collect();
        $fetch = fn () => OutlineProfile::where('user_id',$user->id)->where('instance_id',$instance->id)
            ->where('device','<=',self::deviceLimit($user))->orderBy('device')->get();
        $profiles = $fetch();
        if ($profiles->count() < self::deviceLimit($user)) {
            DB::transaction(function () use ($user,$instance) {
                $locked = DB::table('v2_user')->where('id',$user->id)->lockForUpdate()->first();
                abort_unless($locked && self::eligible($locked),403);
                $current = VpnCountries::choose($locked,(int)$instance->id);
                if (OutlineProfile::where('user_id',$current->id)->where('instance_id',$instance->id)
                    ->where('device','<=',self::deviceLimit($current))->count() < self::deviceLimit($current)) {
                    $this->provision($current);
                }
            },3);
            $profiles = $fetch();
        }
        $base = $this->configurationBaseUrl();
        return $profiles->map(function (OutlineProfile $profile) use ($user, $base) {
                $path = route('outline.key', ['token' => $user->token, 'device' => $profile->device] + (!empty($user->vpn_countries) ? ['country'=>$profile->instance_id] : []), false);
                return ['device' => $profile->device, 'url' => $base.$path];
            });
    }

    private function configurationBaseUrl(): string
    {
        $publicUrls = explode(',', (string) RuntimeSetting::get('subscribe_url', ''));
        foreach ($publicUrls as $url) {
            $parts = parse_url(Helper::replaceByPattern(trim($url)));
            if (!empty($parts['host']) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                $port = $parts['port'] ?? 443;
                return 'ssconf://'.$parts['host'].($port === 443 ? '' : ':'.$port).rtrim($parts['path'] ?? '', '/');
            }
        }

        // The Outline client fetches this over HTTPS. The control panel may use a different port.
        $parts = parse_url((string) config('app.url'));
        return 'ssconf://'.($parts['host'] ?? request()->getHost()).rtrim($parts['path'] ?? '', '/');
    }

    public function key(object $user, int $device): array
    {
        abort_unless(self::eligible($user) && $device > 0 && $device <= self::deviceLimit($user), 403);
        $instance = OutlineInstance::findOrFail($user->outline_instance_id);
        abort_unless($instance->servesExisting(), 403);
        $profile = OutlineProfile::where('instance_id', $instance->id)->where('user_id', $user->id)
            ->where('device', $device)->firstOrFail();
        return ['server' => $instance->endpoint_host, 'server_port' => (int) $instance->port,
            'password' => $profile->secret, 'method' => self::METHOD];
    }

    public function queue(OutlineInstance $instance, string $action): void
    {
        $instance->update(['status' => match ($action) {
            'delete'=>'deleting', 'disable'=>'stopping', default=>'queued',
        }, 'last_error' => null]);
        VpnOperation::record('outline', $instance->id, $action);
        SyncOutline::dispatch($instance->id)->afterCommit();
    }

    public function tick(): void
    {
        if (!Schema::hasTable('speedbox_outline_instances')) return;
        OutlineInstance::where(fn ($q) => $q->where('enabled', true)->orWhereIn('status', ['stopping','stop_failed','deleting']))
            ->eachById(fn (OutlineInstance $instance) => SyncOutline::dispatch($instance->id));
    }

    public function synchronize(int $id): bool
    {
        $lock = Cache::lock('outline:sync:'.$id, 240);
        if (!$lock->get()) return false;
        $operation = null;
        try {
            $instance = OutlineInstance::with('server')->find($id);
            if (!$instance || VpnOperation::transferPending('outline', $id)) return true;
            $operation = VpnOperation::start('outline', $id) ?? VpnOperation::where('service_type', 'outline')
                ->where('instance_id', $id)->where('status','running')->latest('id')->first();
            if ($operation?->action === 'delete') {
                $this->retire($instance, $operation);
                return true;
            }
            if (!$instance->enabled && !$operation && !in_array($instance->status, ['stopping','stop_failed'], true)) return true;
            $operation?->recordProgress(30, 'دریافت مصرف و تنظیم کلیدهای Outline.');
            if ($instance->enabled) {
                $started = time();
                $request = ['owner'=>$instance->owner_id];
                $retired = DB::table(self::FINAL_USAGE)->where('instance_id', $id)->pluck('identity')->all();
                if ($retired) $request['retired'] = $retired;
                $report = $this->remote->request('outline', $instance->server, 'report', $request);
                app(ManagedVpnOnline::class)->observeOutlineSync($instance, $report, $started);
                $absent = array_intersect($retired, $report['absent'] ?? []);
                $this->ingest($instance, $report['metrics'] ?? throw new RuntimeException('Missing Outline counters.'), $absent);
                $this->applyHost($instance);
            } else {
                $this->stopHost($instance);
            }
            $instance->update(['status' => $instance->enabled ? 'ready' : 'disabled', 'last_error' => null, 'last_synced_at' => $instance->enabled ? now() : null]);
            $operation?->recordProgress(100, 'تنظیمات Outline اعمال شد.', 'succeeded');
        } catch (Throwable $error) {
            $message = $error instanceof RuntimeException && $error->getCode() === 1001
                ? 'ارتباط با سرور Outline برقرار نشد.' : 'تنظیمات Outline روی سرور اعمال نشد. پورت TCP و UDP را بررسی کنید.';
            OutlineInstance::whereKey($id)->whereNot('status', 'deleting')
                ->update(['status' => isset($instance) && !$instance->enabled ? 'stop_failed' : 'failed', 'last_error' => $message]);
            $operation?->fail($message);
            OutlineInstance::whereKey($id)->where('status', 'deleting')->update(['status' => 'delete_failed', 'last_error' => $message]);
        } finally {
            $lock->release();
        }
        return true;
    }

    public function applyHost(OutlineInstance $instance, bool $recovery = false): void
    {
        $base = ['owner' => $instance->owner_id, 'port' => $instance->port, 'policy_version' => 2];
        $policy = $base + $this->policies($instance);
        $started = time();
        $result = $this->remote->request('outline', $instance->server, 'apply', $policy);
        if (!$recovery) app(ManagedVpnOnline::class)->observeOutlineSync($instance, $result, $started);
    }

    public function stopHost(OutlineInstance $instance): void
    {
        $result = $this->remote->request('outline', $instance->server, 'stop', ['owner' => $instance->owner_id]);
        if (($result['stopped'] ?? false) !== true) throw new RuntimeException('Outline shutdown not confirmed.');
        $this->ingest($instance, $result['metrics'] ?? throw new RuntimeException('Missing final Outline counters.'));
        DB::table('speedbox_outline_profiles')->where('instance_id', $instance->id)
            ->where('last_seen_at', '>', 0)->update(['last_seen_at'=>0]);
        Cache::forget(ManagedVpnOnline::outlineCountsKey($instance));
        Cache::forget(ManagedVpnOnline::outlineKey($instance->id, $instance->managed_server_id));
    }

    private function policies(OutlineInstance $instance): array
    {
        // Keep all device baselines, including keys above a reduced device limit.
        // Reading accounts and keys in one snapshot prevents inconsistent budgets.
        $policy = $accounts = $baseline = [];
        $activity = new VpnCountryActivity('outline',(int)$instance->id);
        $profiles = OutlineProfile::from('speedbox_outline_profiles as p')
            ->leftJoin('v2_user as u', 'u.id', '=', 'p.user_id')
            ->where('p.instance_id', $instance->id)->orderBy('p.user_id')->orderBy('p.device')
            ->select(['p.*','u.service_type','u.banned','u.expired_at','u.device_limit','u.u','u.d',
                'u.transfer_enable','u.outline_instance_id',...VpnCountries::columns('u.')])->cursor();
        foreach ($profiles->chunkWhile(fn ($row, $_, $group) => $row->user_id == $group->first()->user_id) as $keys) {
            $user = $keys->first();
            $id = $user->user_id;
            $eligible = in_array((int)$instance->id,VpnCountries::ids($user),true) && self::eligible($user);
            $shared = $eligible ? $activity->forAccount($user) : null;
            $budget = $keys->sum(fn ($key) => $key->uploaded + $key->downloaded)
                + ($shared['bytes'] ?? max(0, (int) $user->transfer_enable - (int) $user->u - (int) $user->d));
            foreach ($keys as $key) {
                $baseline[$key->identity] = ['up'=>(int) $key->uploaded, 'down'=>(int) $key->downloaded];
                if (!$eligible) continue;
                $accounts[$key->identity] = (string) $id;
                if ($key->device > self::deviceLimit($user) || isset($shared['blocked'][$key->id])) continue;
                $policy[] = ['id'=>$key->identity, 'secret'=>$key->secret, 'account'=>(string) $id,
                    'expires'=>(int) ($user->expired_at ?: PHP_INT_MAX), 'budget'=>$budget];
            }
        }
        $activity->finish();
        return ['keys'=>$policy, 'accounts'=>(object) $accounts, 'baseline'=>(object) $baseline];
    }

    // Column names come from the callers below. Only integer ids and counters enter SQL.
    private static function updateCounters($query, array $updates, array $timestamps = []): void
    {
        foreach (array_chunk($updates, 400, true) as $rows) {
            $fields = $timestamps;
            foreach (array_keys(reset($rows)) as $column) {
                $sql = 'CASE id';
                foreach ($rows as $id => $values) $sql .= ' WHEN '.(int)$id.' THEN '.(int)$values[$column];
                $fields[$column] = DB::raw($sql.' ELSE '.$column.' END');
            }
            (clone $query)->whereIn('id', array_keys($rows))->update($fields);
        }
    }

    private function settleRemoved(int $instanceId, array $metrics, array $absent): void
    {
        // Old engines can keep reporting revoked keys. Read only pending watermarks.
        $absent = array_fill_keys($absent, true);
        $pending = DB::table(self::FINAL_USAGE)->where('instance_id', $instanceId);
        (clone $pending)->select('id')->chunkById(200, function ($keys) use ($pending, $metrics, $absent) {
            DB::transaction(function () use ($pending, $keys, $metrics, $absent) {
                $rows = (clone $pending)->whereIn('id', $keys->pluck('id'))->orderBy('id')->lockForUpdate()->get();
                $daily = new DailyUserTraffic();
                $updates = $done = [];
                $now = time();
                foreach ($rows as $row) {
                    $entry = $metrics[$row->identity] ?? null;
                    if (!$entry) {
                        // Deleted before first publication, or already settled on a previous host.
                        // Never assume zero traffic from a missing or failed report.
                        if (!isset($absent[$row->identity])) continue;
                        $entry = ['up'=>$row->uploaded, 'down'=>$row->downloaded, 'detached'=>true];
                    }
                    $up = max(0, $entry['up'] - $row->uploaded);
                    $down = max(0, $entry['down'] - $row->downloaded);
                    $daily->add((int)$row->user_id, $up, $down);
                    // Start the grace period only after a confirmed removal. Late bytes reset it.
                    $confirmed = ($entry['detached'] ?? false) === true
                        ? (($up || $down) ? $now : ($row->confirmed_at ?: $now)) : 0;
                    if ($confirmed && $confirmed <= $now - 86400) $done[] = $row->id;
                    elseif ($up || $down || $confirmed != $row->confirmed_at) {
                        $updates[$row->id] = ['uploaded'=>$row->uploaded + $up,
                            'downloaded'=>$row->downloaded + $down, 'confirmed_at'=>$confirmed];
                    }
                }
                if ($done) (clone $pending)->whereIn('id', $done)->delete();
                self::updateCounters($pending, $updates);
                $daily->flush($now);
            }, 3);
        });
    }

    private function ingest(OutlineInstance $instance, array $metrics, array $absent = []): void
    {
        foreach ($metrics as $identity => $entry) {
            if (!preg_match('/^[a-f0-9]{32}$/D', (string) $identity) || !is_array($entry)) {
                throw new RuntimeException('Invalid Outline report.');
            }
            foreach (['up', 'down'] as $field) {
                if (!is_int($entry[$field] ?? null) || $entry[$field] < 0) throw new RuntimeException('Invalid Outline total.');
            }
        }
        $profiles = DB::table('speedbox_outline_profiles')->where('instance_id', $instance->id);
        $changed = [];
        $known = 0;
        foreach ((clone $profiles)->select(['identity','user_id','uploaded','downloaded'])->cursor() as $row) {
            if (isset($metrics[$row->identity])) $known++;
            $entry = $metrics[$row->identity] ?? ['up'=>0,'down'=>0];
            if ($entry['up'] < $row->uploaded || $entry['down'] < $row->downloaded) {
                throw new RuntimeException('شمارنده‌های Outline کاهش یافته‌اند.');
            }
            if ($entry['up'] != $row->uploaded || $entry['down'] != $row->downloaded) $changed[$row->user_id] = true;
        }

        // Lock users, then keys in deterministic order. Only bill deltas read
        // inside the transaction, including when a partial sync is retried.
        $checkRetired = $known < count($metrics);
        ksort($changed, SORT_NUMERIC);
        foreach (array_chunk(array_keys($changed), 200) as $ids) {
            $missing = DB::transaction(function () use ($instance, $profiles, $metrics, $ids) {
                $users = DB::table('v2_user')->where('service_type', 'outline')
                    ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id','u','d'])->keyBy('id');
                $rows = (clone $profiles)->whereIn('user_id', $ids)->orderBy('user_id')->orderBy('device')
                    ->lockForUpdate()->get(['id','identity','user_id','uploaded','downloaded']);
                $daily = new DailyUserTraffic();
                $samples = $balances = [];
                $now = time();
                foreach ($rows->groupBy('user_id') as $id => $keys) {
                    if (!$user = $users->get($id)) continue;
                    $up = $down = 0;
                    foreach ($keys as $key) {
                        if (!isset($metrics[$key->identity])) continue;
                        $entry = $metrics[$key->identity];
                        $du = $entry['up'] - $key->uploaded;
                        $dd = $entry['down'] - $key->downloaded;
                        if ($du < 0 || $dd < 0) throw new RuntimeException('Outline counters decreased.');
                        if (!$du && !$dd) continue;
                        $up += $du;
                        $down += $dd;
                        $samples[$key->id] = ['uploaded'=>$entry['up'], 'downloaded'=>$entry['down']];
                    }
                    if ($up || $down) $balances[$id] = ['u'=>$user->u + $up, 'd'=>$user->d + $down];
                    $daily->add((int)$id, $up, $down);
                }
                self::updateCounters($profiles, $samples, ['updated_at'=>now()]);
                self::updateCounters(DB::table('v2_user'), $balances, ['t'=>$now, 'updated_at'=>$now]);
                $daily->flush($now);
                return $users->count() !== count($ids);
            }, 3);
            $checkRetired = $checkRetired || $missing;
        }
        if ($checkRetired || $absent) $this->settleRemoved((int)$instance->id, $metrics, $absent);

        // Time-based reservations may be due even when the last delta was zero.
        $due = DB::table('speedbox_subscription_reservations as r')->join('v2_user as u', 'u.id', '=', 'r.reserved_user_id')
            ->where('u.outline_instance_id', $instance->id)->where('u.service_type','outline')
            ->where('r.state','reserved')->where('u.banned',0)
            ->where(fn ($q) => $q->whereBetween('u.expired_at',[1,time()])
                ->orWhere(fn ($a) => $a->where('r.trigger_on_quota',1)->whereRaw('(u.u + u.d) >= u.transfer_enable')))
            ->pluck('u.id');
        foreach ($due as $id) {
            try {
                app(SubscriptionReservationService::class)->activateIfDue((int) $id);
            } catch (\DomainException|\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                DB::table('speedbox_subscription_reservations')->where('reserved_user_id',$id)
                    ->update(['last_error'=>mb_substr($error->getMessage(),0,1000)]);
            }
        }
    }

    private function retire(OutlineInstance $instance, VpnOperation $operation): void
    {
        $retirement = app(VpnServiceRetirement::class);
        $retirement->assertDeletable('outline', $instance->id);
        $cleanup = new VpnCleanup('outline', $instance->id);
        $cleanup->host($instance->server, ['owner' => $instance->owner_id], before: function () use ($instance, $retirement) {
            $this->stopHost($instance);
            $retirement->assertDeletable('outline', $instance->id);
        });
        DB::transaction(function () use ($instance, $retirement, $operation, $cleanup) {
            OutlineInstance::whereKey($instance->id)->lockForUpdate()->firstOrFail();
            $retirement->retire('outline', $instance->id);
            $instance->delete();
            $operation->recordProgress(100, 'Outline از پنل حذف شد.'.$cleanup->save(), 'succeeded');
        }, 3);
    }
}
