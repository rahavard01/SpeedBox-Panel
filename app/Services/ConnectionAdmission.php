<?php

namespace App\Services;

use App\Models\ProxyServer;
use Illuminate\Support\Facades\DB;

final class ConnectionAdmission
{
    public const TTL = 60;
    public const WINDOW = 300;
    public const MAX_BYTES = 256 * 1024 * 1024;

    // Presence is short lived. Admission must also count a disconnected node's
    // outstanding reservation, even when it no longer appears online.
    private static function active($query, int $now): void
    {
        $query->where('expires_at', '>', $now)->orWhere('reserved_until', '>', $now);
    }

    public function handle(ProxyServer $node, array $input): array
    {
        $ip = inet_ntop(inet_pton($input['source_ip']));
        if (str_starts_with($ip, '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $ip = substr($ip, 7);
        return DB::transaction(function () use ($node, $input, $ip) {
            // One account lock serializes admission across every node and both kernels.
            $user = DB::table('v2_user')->where('id', $input['user_id'])->lockForUpdate()
                ->first(['id', 'device_limit', 'group_id', 'banned', 'expired_at', 'u', 'd', 'transfer_enable',
                    'uuid', 'subscription_generation', 'service_type']);
            if (!$user) return ['allowed' => false, 'revoked' => true];
            if (DB::connection()->getDriverName() === 'sqlite') {
                // SQLite has no row locks: acquire its write lock before counting.
                // A concurrent stale snapshot is retried by the transaction below.
                DB::table('v2_user')->where('id', $user->id)->update(['device_limit' => $user->device_limit]);
            }
            $leases = DB::table('speedbox_connection_leases')->where('user_id', $user->id);
            $own = (clone $leases)->where('node_id', $node->id)->where('source_ip', $ip);
            if ($input['operation'] === 'release') {
                $owner = (clone $own)->where('lease_id', $input['lease_id']);
                $now = time();
                // A replacement process cannot release its predecessor's offline reservation.
                if ((clone $owner)->where('predecessor_until', '<=', $now)->where(fn ($q) => self::active($q, $now))->delete()
                    || $owner->where('predecessor_until', '>', $now)->update([
                        'expires_at' => 0, 'lease_id' => '', 'reserved_until' => DB::raw('predecessor_until'),
                    ])) {
                    DB::table('v2_user')->where('id', $user->id)->update(['v2ray_last_seen_at' => time()]);
                }
                return ['allowed' => true];
            }
            $now = time();
            $renew = $input['operation'] === 'renew';
            if (!$renew) {
                // A new acquisition must not inherit the ordering of an expired owner.
                (clone $leases)->where('expires_at', '<=', $now)->where('reserved_until', '<=', $now)->delete();
            }
            // One indexed read under the same per-account lock for both identity
            // and oldest-distinct-address ordering. No DELETE on the renewal path.
            $ips = [];
            $owned = false;
            $predecessor = $held = $previousBytes = $previousUntil = 0;
            foreach ((clone $leases)->where(fn ($q) => self::active($q, $now))->orderBy('id')
                ->get(['node_id', 'source_ip', 'lease_id', 'reserved_until', 'reserved_bytes', 'predecessor_until']) as $lease) {
                $ips[$lease->source_ip] ??= count($ips);
                if ((int) $lease->node_id === (int) $node->id && $lease->source_ip === $ip) {
                    $owned = hash_equals($lease->lease_id, $input['lease_id']);
                    if ($lease->reserved_until > $now) {
                        $previousBytes = (int) $lease->reserved_bytes;
                        $previousUntil = (int) $lease->reserved_until;
                        $predecessor = $owned ? (int) $lease->predecessor_until : $previousUntil;
                    }
                } elseif ($lease->reserved_until > $now) {
                    $held += (int) $lease->reserved_bytes;
                }
            }
            $groupId = (int) $user->group_id;
            $hasGroup = in_array($groupId, array_map('intval', $node->group_ids ?: []), true);
            // A child can only add access; avoid loading every child and its
            // protocol/certificate configuration when the parent already grants it.
            if (!$hasGroup) {
                foreach (ProxyServer::where('parent_id', $node->id)->where('enabled', true)
                    ->get(['group_ids', 'transfer_enable', 'u', 'd']) as $child) {
                    if ((!$child->transfer_enable || $child->u + $child->d < $child->transfer_enable)
                        && in_array($groupId, array_map('intval', $child->group_ids ?: []), true)) {
                        $hasGroup = true;
                        break;
                    }
                }
            }
            if (($node->transfer_enable && $node->u + $node->d >= $node->transfer_enable)
                || !$hasGroup || $user->service_type !== 'v2ray'
                || $user->banned || !SubscriptionValidity::unexpired($user->expired_at, $now)
                || (int) $user->u + (int) $user->d >= (int) $user->transfer_enable) return ['allowed' => false, 'revoked' => true];
            if ($renew && !$owned) return ['allowed' => false];
            $limit = (int) ($user->device_limit ?? 0);
            $index = $ips[$ip] ?? false;
            // Existing addresses count once across nodes. On a reduced limit,
            // renew only the oldest addresses until the other links drain.
            if ($limit > 0 && (($index === false && count($ips) >= $limit) || ($index !== false && $index >= $limit))) return ['allowed' => false];
            $ttl = SubscriptionValidity::hasExpiry($user->expired_at)
                ? min(self::TTL, (int) $user->expired_at - $now) : self::TTL;
            if ($ttl <= 5) return ['allowed' => false, 'revoked' => true];
            $extra = [];
            $until = $previousUntil;
            $reserved = $previousBytes;
            if ($renew && ($input['continuity'] ?? false)) {
                $seconds = SubscriptionValidity::hasExpiry($user->expired_at)
                    ? min(self::WINDOW, (int) $user->expired_at - $now) : self::WINDOW;
                if ($seconds <= 5) return ['allowed' => false];
                $ttl = min($ttl, $seconds);
                // Allocate from the remaining billed quota under the account lock.
                // Use the highest scheduled price, even across a tariff transition.
                $rate = max(1.0, (float) $node->rate);
                if ($node->rate_time_enable) {
                    foreach ($node->rate_time_ranges ?? [] as $range) $rate = max($rate, (float) ($range['rate'] ?? 0));
                }
                $available = max(0, (int) $user->transfer_enable - (int) $user->u - (int) $user->d - $held);
                $bytes = min(self::MAX_BYTES, (int) floor($available / (2 * $rate)));
                if ($node->transfer_enable) $bytes = min($bytes, max(0, (int) ($node->transfer_enable - $node->u - $node->d)));
                if ($seconds > self::TTL && $bytes >= 8 * 1024 * 1024) {
                    // A dropped reply must not free a previously granted seat.
                    $until = max($until, $now + $seconds);
                    $reserved = max($reserved, (int) ceil($bytes * $rate));
                    $extra['continuity'] = [
                        'seconds' => $seconds, 'bytes' => $bytes,
                        'generation' => (int) $user->subscription_generation,
                        'identity' => hash('sha256', (string) $user->uuid),
                    ];
                }
            }
            // The existing unique owner key makes this one round trip, preserving
            // the row ID used to order addresses when a device limit is reduced.
            DB::table('speedbox_connection_leases')->upsert([[
                'user_id' => $user->id, 'node_id' => $node->id, 'source_ip' => $ip,
                'lease_id' => $input['lease_id'], 'expires_at' => $now + self::TTL,
                'predecessor_until' => $predecessor, 'reserved_until' => $until, 'reserved_bytes' => $reserved,
            ]], ['user_id', 'node_id', 'source_ip'], ['lease_id', 'expires_at', 'reserved_until', 'reserved_bytes', 'predecessor_until']);
            return ['allowed' => true, 'ttl' => $ttl] + $extra;
        }, 3);
    }

    // A missed release is evidence only up to the last successful renewal.
    // Save that observation before pruning. A concurrent extension is never deleted.
    public function pruneExpired(): void
    {
        $now = time();
        DB::table('speedbox_connection_leases')->where('expires_at', '<=', $now)->where('reserved_until', '<=', $now)
            ->select(['id', 'user_id', 'expires_at'])->chunkById(500, function ($leases) use ($now) {
                $seen = [];
                foreach ($leases as $lease) {
                    $seen[$lease->user_id] = max($seen[$lease->user_id] ?? 0, (int) $lease->expires_at - self::TTL);
                }
                $case = 'CASE id';
                foreach ($seen as $uid => $at) $case .= ' WHEN '.(int) $uid.' THEN '.$at;
                $case .= ' END';
                DB::transaction(function () use ($case, $seen, $now, $leases) {
                    DB::table('v2_user')->whereIn('id', array_keys($seen))
                        ->whereRaw("COALESCE(v2ray_last_seen_at, 0) < ($case)")
                        ->update(['v2ray_last_seen_at' => DB::raw($case)]);
                    DB::table('speedbox_connection_leases')->whereIn('id', $leases->pluck('id'))
                        ->where('expires_at', '<=', $now)->where('reserved_until', '<=', $now)->delete();
                }, 3);
            });
    }
}
