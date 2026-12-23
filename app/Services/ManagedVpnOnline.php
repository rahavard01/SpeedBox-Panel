<?php

namespace App\Services;

use App\Jobs\PollManagedVpnOnline;
use App\Models\{IpsecInstance, OutlineInstance, VpnOperation, WireGuardInstance};
use Illuminate\Support\Facades\{Cache, DB, Schema};
use RuntimeException;

final class ManagedVpnOnline
{
    public const IPSEC_STATES = ['ready', 'queued', 'failed'];
    public const WIREGUARD_STATES = ['ready', 'sync_queued', 'failed'];
    public const WIREGUARD_ACTIVITY_WINDOW = 60;
    public const OUTLINE_ACTIVITY_WINDOW = 20;
    // A valid empty sample still clears immediately. This bound only bridges
    // missing reports when minute jobs delay the five-second queue worker.
    public const OUTLINE_STALE_AFTER = 45;

    private const PAGE_SIZE = 1000;
    private const INSTANCES = [
        'ipsec' => IpsecInstance::class,
        'outline' => OutlineInstance::class,
        'wireguard' => WireGuardInstance::class,
    ];

    public function __construct(
        private readonly ManagedVpnHost $host,
        private readonly WireGuardRemote $wireguard,
    ) {}

    public function dispatch(): void
    {
        // Bound each branch independently. Keep the legacy scan for partial schemas
        // and drivers that cannot execute the union. Never retry a dispatch.
        try {
            $query = null;
            foreach (array_keys(self::INSTANCES) as $service) {
                $page = $this->pollable($service)->select('id')->selectRaw('? as service', [$service])
                    ->orderBy('id')->limit(self::PAGE_SIZE)->toBase();
                $branch = DB::query()->fromSub($page, 'page_'.$service);
                $query = $query ? $query->unionAll($branch) : $branch;
            }
            $pages = $query->get()->groupBy('service');
        } catch (\Illuminate\Database\QueryException) {
            $this->dispatchSeparately();
            return;
        }

        foreach (array_keys(self::INSTANCES) as $service) {
            $page = $pages->get($service);
            if (!$page) continue;
            foreach ($page->sortBy('id') as $row) {
                PollManagedVpnOnline::dispatch($service, (int) $row->id);
            }
            if ($page->count() === self::PAGE_SIZE) {
                $this->dispatchAfter($service, (int) $page->max('id'));
            }
        }
    }

    private function dispatchSeparately(): void
    {
        foreach (self::INSTANCES as $service => $model) {
            if (!Schema::hasTable((new $model)->getTable())) continue;
            $this->dispatchAfter($service);
        }
    }

    private function dispatchAfter(string $service, ?int $after = null): void
    {
        $query = $this->pollable($service)->select('id');
        if ($after !== null) $query->where('id', '>', $after);
        $query->eachById(
            fn ($instance) => PollManagedVpnOnline::dispatch($service, (int) $instance->id),
            self::PAGE_SIZE
        );
    }

    private function pollable(string $service)
    {
        $model = self::INSTANCES[$service];
        $query = $model::where('enabled', true);
        if ($service === 'ipsec') return $query->whereNotNull('last_synced_at')->whereIn('status', self::IPSEC_STATES);
        if ($service === 'outline') return $query->whereNotNull('last_synced_at')->whereIn('status', OutlineInstance::DEPLOYED_STATES);

        // A failed ingress/policy sync does not invalidate activity at the exit.
        return $query->whereNotNull('public_key')->whereIn('status', self::WIREGUARD_STATES);
    }

    public static function usageKey(int $id, int $server): string
    {
        return "wireguard:usage:$id:$server";
    }

    public static function outlineKey(int $id, int $server): string
    {
        return "outline:usage:$id:$server";
    }

    public static function ipsecKey(int $id, int $server): string
    {
        return "ipsec:live:$id:$server";
    }

    public static function outlineCountsKey(OutlineInstance $instance): string
    {
        return self::outlineKey($instance->id, $instance->managed_server_id).":counts:{$instance->port}:{$instance->owner_id}";
    }

    public function refresh(string $service, int $id): void
    {
        $model = self::INSTANCES[$service] ?? null;
        if (!$model) return;
        // The gateway serializes Outline snapshots with its local sweep.
        $lockName = $service.':presence:';
        $lock = Cache::lock($lockName.$id, 60);
        if (!$lock->get()) return;
        try {
            $instance = $this->pollable($service)->with('server')->find($id);
            if (!$instance?->server || VpnOperation::transferPending($service, $id)) return;

            // Avoid rapid retries against an unreachable failed installation.
            if ($instance->status === 'failed'
                && !Cache::add($service.':failed-poll:'.$id, true, 15)) return;
            $started = time();
            $report = $service === 'wireguard'
                ? $this->wireguard->withinBudget(18, fn () => $this->wireguard->call($instance, 'report_online', [
                    'owner_id' => $instance->owner_id, 'interface' => $instance->interface, 'include_usage' => true,
                ]))
                : $this->host->withinBudget(18, fn () => $this->host->request($service, $instance->server, 'report_online', [
                    'owner' => $instance->owner_id,
                ]));

            if ($service === 'outline') {
                $usage = $report['usage'] ?? null;
                if (!is_array($usage)) throw new RuntimeException('Invalid Outline usage.');
                foreach ($usage as $key => $total) {
                    if (!$this->validKey('outline', $key) || !is_int($total) || $total < 0) {
                        throw new RuntimeException('Invalid Outline total.');
                    }
                }
                $this->publishOutline($instance, $report, $started, $usage);
                return;
            }

            $values = $report['online'] ?? null;
            if (!is_array($values)) throw new RuntimeException('Invalid VPN presence report.');
            foreach ($values as $key => $value) {
                if (!is_int($value) || $value < 0 || !$this->validKey($service, $key)) {
                    throw new RuntimeException('Invalid VPN presence entry.');
                }
            }

            if ($service === 'ipsec') {
                $usage = $report['usage'] ?? [];
                if (!is_array($usage)) throw new RuntimeException('Invalid IPsec snapshot.');
                foreach ($usage as $uid => $total) {
                    if (!is_int($uid) || $uid <= 0 || !is_int($total) || $total < 0) {
                        throw new RuntimeException('Invalid IPsec total.');
                    }
                }
                $counts = $report['protocol_counts'] ?? null;
                if ($counts !== null) {
                    foreach (IpsecInstance::PROTOCOLS as $protocol) {
                        if (!is_int($counts[$protocol] ?? null) || $counts[$protocol] < 0) {
                            throw new RuntimeException('Invalid IPsec session count.');
                        }
                    }
                    if ($counts['ikev2'] + $counts['l2tp'] !== array_sum($values)) {
                        throw new RuntimeException('Inconsistent IPsec session count.');
                    }
                }
                $stored = $this->store($service, $id, $values, function () use ($instance, $id) {
                    return $this->pollable('ipsec')->whereKey($id)
                        ->where($instance->only(['owner_id','managed_server_id']))
                        ->lockForUpdate()->first(['id']) && !VpnOperation::transferPending('ipsec', $id);
                });
                if ($stored) {
                    VpnCountryActivity::observe('ipsec', $id, $values, $started);
                    Cache::put(self::ipsecKey($id, $instance->managed_server_id),
                        ['online'=>$values, 'usage'=>$usage], 45);
                    $key = self::ipsecKey($id, $instance->managed_server_id).':counts';
                    if ($counts === null) Cache::forget($key);
                    else Cache::put($key, $counts, max(0, $started + 45 - time()));
                }
                return;
            }

            // Compare ages in one clock domain. Do not extend an old sample
            // by time spent waiting for the SSH response.
            $sample = $report['sampled_at'] ?? null;
            if (is_int($sample) && $sample > 0) {
                foreach ($values as $key => $seen) {
                    $values[$key] = max(0, $started - max(0, $sample - $seen));
                }
            }
            $stored = $this->store('wireguard', $id, $values, function () use ($instance, $id) {
                // Refuse late responses from a moved/disabled/deleted installation.
                $current = $this->pollable('wireguard')->whereKey($id)
                    ->where($instance->only(['owner_id','interface','managed_server_id','public_key']))
                    ->lockForUpdate()->first(['id']);
                return $current && !VpnOperation::transferPending('wireguard', $id);
            });
            if (!$stored) return;
            VpnCountryActivity::observe('wireguard', $id, $values, $started);
            $key = self::usageKey($id, (int) $instance->managed_server_id);
            $usage = $report['usage'] ?? null;
            if (!is_array($usage) || !$usage) {
                Cache::forget($key);
                return;
            }
            foreach ($usage as $uid => $bytes) {
                if (!is_int($uid) || $uid <= 0 || !is_int($bytes) || $bytes < 0) return;
            }
            Cache::put($key, $usage, 20);
        } finally {
            $lock->release();
        }
    }

    // Billing and policy publication already sample the same live counters.
    // Presence is best-effort and must never prevent quota enforcement.
    public function observeOutlineSync(OutlineInstance $instance, array $report, int $started): void
    {
        if (!isset($report['sampled_ns'])) return; // Old helper or no running listener.
        try {
            $this->publishOutline($instance, $report, $started);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function publishOutline(OutlineInstance $instance, array $report, int $started, ?array $usage = null): void
    {
        $id = (int) $instance->id;
        $sample = $report['sampled_at'] ?? null;
        $stamp = $report['sampled_ns'] ?? null;
        $active = $report['active_keys'] ?? null;
        $values = $report['online'] ?? null;
        if (!is_int($sample) || $sample <= 0 || !is_array($values)
            || ($active !== null && (!is_int($active) || $active < count($values)))
            || ($stamp !== null && (!is_int($stamp) || $stamp <= 0))) {
            throw new RuntimeException('Invalid Outline snapshot.');
        }
        if (time() - $started >= self::OUTLINE_ACTIVITY_WINDOW) return;
        foreach ($values as $key => $seen) {
            if (!$this->validKey('outline', $key) || !is_int($seen) || $seen <= 0 || $seen > $sample) {
                throw new RuntimeException('Invalid Outline activity.');
            }
            $age = $sample - $seen;
            if ($age >= self::OUTLINE_ACTIVITY_WINDOW) unset($values[$key]);
            else $values[$key] = $started - $age;
        }

        // Serialize only publication, never the SSH requests. A late reply
        // must not clear a newer active key or resurrect a signed-out one.
        $order = "outline:sample:$id:{$instance->managed_server_id}:{$instance->port}:{$instance->owner_id}";
        $lock = Cache::lock("outline:publish:$id", 15);
        if (!$lock->get()) return;
        try {
            $last = Cache::get($order);
            if ($last !== null && ($stamp === null || $stamp <= $last)) return;
            $stored = $this->store('outline', $id, $values, function () use ($instance, $id) {
                return $this->pollable('outline')->whereKey($id)
                    ->where($instance->only(['owner_id','managed_server_id','port']))
                    ->lockForUpdate()->first(['id']) && !VpnOperation::transferPending('outline', $id);
            });
            if (!$stored) return;
            VpnCountryActivity::observe('outline', $id, $values, $started);
            if ($stamp !== null) Cache::put($order, $stamp, 60);
            $counts = self::outlineCountsKey($instance);
            if ($active === null) Cache::forget($counts);
            else Cache::put($counts, ['online'=>count($values), 'active'=>$active],
                max(0, $started + self::OUTLINE_STALE_AFTER - time()));
            if ($usage !== null) Cache::put(self::outlineKey($id, $instance->managed_server_id), $usage, 45);
        } finally {
            $lock->release();
        }
    }

    private function validKey(string $service, string|int $key): bool
    {
        return match ($service) {
            'ipsec' => is_int($key) && $key > 0,
            'outline' => preg_match('/^[a-f0-9]{32}$/D', (string) $key) === 1,
            'wireguard' => preg_match('~^[A-Za-z0-9+/]{43}=$~D', (string) $key) === 1,
        };
    }

    private function store(string $service, int $id, array $values, ?callable $valid = null): bool
    {
        [$table, $key, $field] = match ($service) {
            'ipsec' => ['speedbox_ipsec_accounts', 'user_id', 'online'],
            'outline' => ['speedbox_outline_profiles', 'identity', 'last_seen_at'],
            'wireguard' => ['speedbox_wireguard_peers', 'public_key', 'last_activity_at'],
        };
        $profiles = DB::table($table)->where('instance_id', $id);
        $now = time();
        $cutoff = match ($service) {
            'ipsec' => 0,
            'outline' => $now - self::OUTLINE_STALE_AFTER,
            'wireguard' => $now - self::WIREGUARD_ACTIVITY_WINDOW,
        };

        return DB::transaction(function () use ($profiles, $values, $key, $field, $now, $cutoff, $service, $valid) {
            if ($valid && !$valid()) return false;
            // Include previously active rows so a successful empty report clears them.
            // Keep lists bounded for gateways with many configured accounts.
            $changes = [];
            $live = (clone $profiles)->where($field, '>', $cutoff);
            if ($service === 'outline') {
                // Avoid writing the same last-seen timestamp on every five-second poll.
                foreach ($live->pluck($field, $key) as $identity => $seen) {
                    $sample = $values[$identity] ?? 0;
                    if ($sample <= $cutoff) $changes[0][] = $identity;
                    elseif ($sample == $seen) unset($values[$identity]);
                }
            } else {
                foreach ($live->pluck($key) as $identity) {
                    if (($values[$identity] ?? 0) <= $cutoff) $changes[0][] = $identity;
                }
            }
            foreach ($values as $identity => $value) {
                if ($value <= $cutoff) continue;
                $changes[$service === 'ipsec' ? $value : min($value, $now)][] = $identity;
            }
            foreach ($changes as $value => $identities) {
                foreach (array_chunk($identities, 500) as $chunk) {
                    (clone $profiles)->whereIn($key, $chunk)->where($field, '!=', $value)->update([$field => $value]);
                }
            }
            return true;
        }, 3);
    }
}
