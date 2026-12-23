<?php

namespace App\Services;

use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\{Cache, DB};

/** Observation only. Neither DNS authorization nor billing reads this cache. */
final class SmartDnsPresence
{
    private const REPORT_HISTORY = 180; // Existing host retention, independent of presence.
    private const WINDOW = 60;
    private const HOST_SAMPLE = 20;
    private const MAX_GAP = 90;

    public static function tag(int $user, ?string $token, ?string $ip, ?string $generation): array
    {
        if (!$ip || !config('smartdns.presence', true)) return [];
        // A fresh registration, including a return to a previous IP, gets a new identity.
        return ['activity_key' => substr(hash_hmac('sha256',
            implode('|', [$user, $token, $ip, $generation]), (string) config('app.key')), 0, 24)];
    }

    private static function cacheKey(SmartDnsInstance $host): string
    {
        return 'smartdns:activity:'.hash('sha256', implode(':', [
            $host->id, $host->owner_id, $host->managed_server_id, $host->proof_epoch,
        ]));
    }

    // The caller holds the existing per-host renewal lock. Old helpers omit the report.
    public static function receive(SmartDnsInstance $host, array $grants, mixed $report): void
    {
        $now = time();
        $at = $report['at'] ?? null;
        $seen = $report['seen'] ?? null;
        if (!config('smartdns.presence', true) || !is_int($at) || $at < $now - 45 || $at > $now + 2
            || !is_array($seen)) return;
        // Iterate only local grants. A large snapshot or retired tags from the
        // previous lease must not hide activity for the current registrations.
        $valid = $subjects = [];
        foreach ($grants as $grant) {
            $tag = $grant['activity_key'] ?? null;
            if (!$tag || $grant['expires'] <= $now) continue;
            $stamp = $seen[$tag] ?? null;
            if (!is_int($stamp) || $stamp > $at || $stamp <= $at - self::REPORT_HISTORY) continue;
            $valid[$tag] = min($now, $stamp);
            $subjects[(int) $grant['subject']] = $tag;
        }
        $key = self::cacheKey($host);
        if ((Cache::get($key)['at'] ?? 0) >= $at) return;
        Cache::put($key, ['at' => $at, 'seen' => $valid], self::MAX_GAP);
        if ($subjects) self::recordLastSeen($host, $subjects, $valid, $now);
    }

    // Recheck the grant after the RPC. Never use host-supplied account ids or
    // derive presence from t, which survives empty reports and network changes.
    private static function recordLastSeen(SmartDnsInstance $host, array $subjects, array $valid, int $now): void
    {
        [$rows, $hosts] = self::registrations(array_keys($subjects), null, $now);
        $current = $hosts->get($host->id);
        if (!$current || self::cacheKey($current) !== self::cacheKey($host)) return;
        $updates = [];
        foreach ($rows as $row) {
            $tag = $subjects[$row->id];
            $stamp = $valid[$tag];
            if ((int) $row->t >= $stamp) continue;
            foreach (self::routes($row, $hosts) as [$id, $ip, $generation]) {
                if ((int) $id === (int) $host->id && self::tag($row->id, $row->token, $ip, $generation)['activity_key'] === $tag) {
                    $updates[(int) $row->id] = [$stamp, (int) $row->service];
                    break;
                }
            }
        }
        // One write per batch, even with different timestamps. Check the assignment
        // and timestamp again in SQL in case two receiving hosts report concurrently.
        foreach (array_chunk($updates, 250, true) as $batch) {
            $cases = [];
            foreach ($batch as $uid => [$stamp, $service]) {
                $cases[] = sprintf('WHEN id = %d AND smart_dns_instance_id = %d THEN %d', $uid, $service, $stamp);
            }
            $latest = 'CASE '.implode(' ', $cases).' ELSE t END';
            DB::table('v2_user')->whereIntegerInRaw('id', array_keys($batch))
                ->where('service_type', 'smartdns')->where('banned', 0)->where('expired_at', '>', time())
                ->whereRaw("COALESCE(t, 0) < ($latest)")->update(['t' => DB::raw($latest)]);
        }
    }

    private static function registrations(?array $ids, ?string $partnerCode, int $now): array
    {
        $query = DB::table('v2_user as u')
            ->join('speedbox_smart_dns_instances as s', 's.id', '=', 'u.smart_dns_instance_id')
            ->leftJoin('speedbox_smart_dns_accounts as d', fn ($join) => $join->on('d.user_id', '=', 'u.id')->on('d.instance_id', '=', 's.id'))
            ->leftJoin('speedbox_smart_dns_ingress_accounts as e', fn ($join) => $join->on('e.user_id', '=', 'u.id')->on('e.instance_id', '=', 's.ingress_instance_id'))
            ->leftJoin(SmartDnsNetworkBinding::TABLE.' as b', 'b.user_id', '=', 'u.id')
            ->where('u.service_type', 'smartdns')->where('u.banned', 0)->where('u.expired_at', '>', $now)
            ->where('s.enabled', true)->where('s.status', '!=', 'deleting')
            ->where(fn ($q) => $q->whereNull('b.deadline')->orWhere('b.deadline', '<=', $now))
            ->where(fn ($q) => $q->whereNotNull('d.source_ip')->orWhereNotNull('e.source_ip'));
        if ($ids !== null) $query->whereIntegerInRaw('u.id', $ids);
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode, 'u.email');
        $rows = $query->get(['u.id','u.t','u.token','s.id as service','s.ingress_instance_id as edge',
            'd.source_ip as direct_ip','d.grant_generation as direct_gen','e.source_ip as edge_ip','e.grant_generation as edge_gen',
            'b.address as address']);
        if ($rows->isEmpty()) return [$rows, collect()];
        $hosts = SmartDnsInstance::whereIn('id', $rows->pluck('service')->merge($rows->pluck('edge'))->filter()->unique())
            ->where('enabled', true)->where('status', '!=', 'deleting')
            ->get(['id','owner_id','managed_server_id','proof_epoch','configuration','dns_secondary'])->keyBy('id');
        return [$rows, $hosts];
    }

    private static function routes(object $row, \Illuminate\Support\Collection $hosts): \Generator
    {
        $service = $hosts->get($row->service);
        if (!$service) return;
        $managed = !empty($service->configuration['managed_tunnel']);
        $routes = [[$row->edge, $row->edge_ip, $row->edge_gen]];
        if (!$managed) $routes[] = [$row->service, $row->direct_ip, $row->direct_gen];
        elseif ($service->dns_secondary && $row->edge_ip
            && str_contains($row->edge_ip, ':') === str_contains($service->dns_secondary, ':')) {
            $routes[] = [$row->service, $row->edge_ip, $row->edge_gen];
        }
        foreach ($routes as [$id, $ip, $generation]) {
            if ($ip && $hosts->has($id) && (!$row->address || $row->address === $ip)) yield [$id, $ip, $generation];
        }
    }

    public static function counts(?array $ids, ?string $partnerCode, ?array &$unknown = null): array
    {
        if ($ids === [] || !DB::connection()->getSchemaBuilder()->hasTable(SmartDnsNetworkBinding::TABLE) || !config('smartdns.presence', true)) return [];
        $now = time();
        [$rows, $hosts] = self::registrations($ids, $partnerCode, $now);
        $keys = $hosts->mapWithKeys(fn ($host) => [$host->id => self::cacheKey($host)])->all();
        try {
            $samples = $keys ? Cache::many(array_values($keys)) : [];
        } catch (\Throwable) {
            $samples = [];
        }
        $online = [];
        foreach ($rows as $row) {
            $missing = false;
            foreach (self::routes($row, $hosts) as [$id, $ip, $generation]) {
                $sample = $samples[$keys[$id]] ?? [];
                $at = $sample['at'] ?? 0;
                if ($at <= $now - self::MAX_GAP || $at > $now + 2) {
                    $missing = true;
                    continue;
                }
                $key = self::tag($row->id, $row->token, $ip, $generation)['activity_key'];
                $seen = $sample['seen'][$key] ?? null;
                // Allow a delayed minute refresh only for activity in the final
                // host sampling interval. A newer report of inactivity ends grace.
                $freshAtSample = $seen && $seen >= $at - self::HOST_SAMPLE;
                $window = $freshAtSample ? self::MAX_GAP : self::WINDOW;
                if ($seen && $seen <= $at && $seen > $now - $window) {
                    $online[(int) $row->id] = 1;
                    break;
                }
            }
            if ($unknown !== null && $missing && !isset($online[$row->id])) $unknown[(int) $row->id] = true;
        }
        return $online;
    }
}
