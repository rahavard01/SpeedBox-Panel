<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OpenVpnNode;
use App\Services\{DailyUserTraffic, OpenVpnService, SubscriptionReservationService};
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OpenVpnRuntimeController extends Controller
{
    private const SESSIONS = 'speedbox_openvpn_sessions';
    private const PRESENCE_SECONDS = 20;

    public function report(Request $request, int $node)
    {
        $host = OpenVpnNode::findOrFail($node);
        abort_unless(hash_equals($host->material['token'], (string) $request->bearerToken()), 403);
        $events = $request->input('events');
        abort_unless(is_array($events) && array_is_list($events) && count($events) <= 300, 422);
        // Validate the whole envelope before the first write. Laravel wildcard/distinct
        // expansion across thousands of samples per poll is quadratic.
        $seen = [];
        foreach ($events as $event) {
            $id = $event['session'] ?? null;
            abort_unless(is_string($id) && Str::isUuid($id) && !isset($seen[strtolower($id)])
                && is_string($event['identity'] ?? null) && Str::isUuid($event['identity'])
                && in_array($event['kind'] ?? null, ['connect','usage','idle','close'], true), 422);
            $seen[strtolower($id)] = true;
            foreach (['up','down','serial','generation','ceiling'] as $field) {
                $counter = $field === 'up' || $field === 'down';
                if (!$counter && !array_key_exists($field, $event)) continue;
                $value = $event[$field] ?? null;
                abort_unless((is_int($value) || is_string($value)) && filter_var($value, FILTER_VALIDATE_INT) !== false
                    && (int)$value >= ($field === 'serial' ? 1 : 0)
                    && (!$counter || (int)$value <= 4000000000000000000), 422);
            }
        }
        if ($host->desired && (!$host->last_seen_at || $host->last_seen_at->lte(now()->subSeconds(2)))) {
            $host->update(['last_seen_at' => now()]);
        }
        $results = [];
        foreach (array_chunk($events, 50) as $batch) {
            $results += DB::transaction(fn () => $this->batch($host, $batch), 3);
        }
        return response()->json(['data' => (object) $results, 'runtime' => 2])->header('Cache-Control', 'no-store');
    }

    private function batch(OpenVpnNode $host, array $batch): array
    {
        $pool = DB::table('speedbox_openvpn_instances')->where('id', $host->instance_id)->sharedLock()->first();
        $nodes = DB::table('speedbox_openvpn_nodes')->where('instance_id', $host->instance_id)
            ->where('desired', true)->orderBy('id')->sharedLock()->pluck('id');
        $available = $pool && $pool->enabled && !in_array($pool->status, ['deleting', 'stopped'], true)
            && $nodes->contains($host->id);
        $ids = array_column($batch, 'session');
        $names = array_column($batch, 'identity');
        // Look up owners even after certificate rotation. Re-read under account locks below.
        $owners = DB::table(self::SESSIONS)->where('node_id', $host->id)->whereIn('id', $ids)->pluck('user_id')
            ->merge(DB::table('speedbox_openvpn_profiles')->where('instance_id', $host->instance_id)
                ->whereIn('identity', $names)->pluck('user_id'))->unique();
        $users = DB::table('v2_user')->whereIn('id', $owners)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $profiles = DB::table('speedbox_openvpn_profiles')->where('instance_id', $host->instance_id)
            ->whereIn('identity', $names)->sharedLock()->get(['user_id','identity','device'])->keyBy('identity');
        $now = time();
        $sessions = DB::table(self::SESSIONS)->whereIn('user_id', $owners)
            ->where(fn ($q) => $q->whereIn('id', $ids)->orWhere(fn ($live) => $live->whereNull('closed_at')
                ->where(fn ($s) => $s->where('durable', true)->orWhere('expires_at', '>', $now))))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $daily = new DailyUserTraffic();
        $byOwner = $sessions->groupBy('user_id', true);
        $balances = $changed = $created = [];
        $results = [];
        foreach ($batch as $event) {
            $id = $event['session'];
            $session = $sessions->get($id);
            $profile = $profiles->get($event['identity']);
            $uid = $session->user_id ?? $profile?->user_id;
            $user = $users->get($uid);
            if (!$user || ($session && ($session->identity !== $event['identity'] || $session->node_id != $host->id))) {
                $results[$id] = $this->deny('unknown');
                // A deleted account has no key material. Settle only its existing,
                // authenticated session, even when a late close follows a denied poll.
                if (!$user && $session && !$session->closed_at && $session->identity === $event['identity']
                    && $session->node_id == $host->id && in_array($event['kind'], ['usage','idle','close'], true)
                    && (!$session->durable || ($event['serial'] ?? 0) > $session->serial)) {
                    $up = max(0, (int)$event['up'] - $session->uploaded);
                    $down = max(0, (int)$event['down'] - $session->downloaded);
                    $daily->add((int)$session->user_id, $up, $down);
                    $session->uploaded += $up;
                    $session->downloaded += $down;
                    $session->serial = (int)($event['serial'] ?? 0);
                    $session->expires_at = $now;
                    if ($event['kind'] === 'close') $session->closed_at = $now;
                    $changed[] = (array)$session;
                }
                continue;
            }
            if (!$byOwner->has($uid)) $byOwner->put($uid, collect());
            $results[$id] = $this->apply($event, $host, $available, $nodes, $users, $user,
                $profile, $byOwner->get($uid), $session, $now, $daily, $balances, $changed, $created);
        }
        $this->writeBalances($balances, $now);
        // Only upsert sessions already locked by this transaction. A new UUID
        // colliding with a different host must never update the existing owner.
        if ($created) DB::table(self::SESSIONS)->insert($created);
        if ($changed) DB::table(self::SESSIONS)->upsert($changed, ['id'], [
            'uploaded','downloaded','serial','ceiling','device','durable','generation','expires_at','closed_at',
        ]);
        $daily->flush($now);
        return $results;
    }

    // Rows were locked in numeric order. Write only counters, never reinsert a
    // removed user or overwrite unrelated account attributes.
    private function writeBalances(array $balances, int $now): void
    {
        if (!$balances) return;
        $updates = ['t'=>$now];
        foreach (['u','d'] as $column) {
            $sql = 'CASE id';
            foreach ($balances as $id => $user) {
                $sql .= ' WHEN '.(int)$id.' THEN '.(int)$user->$column;
            }
            $updates[$column] = DB::raw($sql.' ELSE '.$column.' END');
        }
        DB::table('v2_user')->whereIn('id', array_keys($balances))->update($updates);
    }

    // Manual and scheduled resets may leave subscription_generation at zero.
    // Both counters are monotonic. Only equality of this opaque cycle number matters.
    private function cycle(object $user): int
    {
        return (int)$user->subscription_generation + (int)$user->reset_count;
    }

    private function deny(string $reason): array
    {
        return ['allowed'=>false, 'reason'=>$reason];
    }

    private function apply(array $event, OpenVpnNode $host, bool $available, Collection $nodes, Collection $users,
        object $user, ?object $profile, Collection $sessions, ?object $session, int $now, DailyUserTraffic $daily,
        array &$balances, array &$changed, array &$created): array
    {
        $kind = $event['kind'];
        $id = $event['session'];
        $serial = (int) ($event['serial'] ?? 0);
        $owned = $user->service_type === 'openvpn' && in_array((int)$host->instance_id, \App\Services\VpnCountries::ids($user), true);
        $validProfile = $profile && $profile->user_id == $user->id;
        if ($session?->closed_at) return $this->deny('closed');
        if ($session?->durable && $serial <= $session->serial) {
            // A late HTTP retry cannot restore a larger budget or undo a close.
            return ['retry'=>true];
        }
        if (!$session && $kind !== 'connect') {
            if ($kind === 'close' && $serial && $validProfile) {
                // A close can beat an admission request whose HTTP response was lost.
                DB::table(self::SESSIONS)->insertOrIgnore(['id'=>$id, 'identity'=>$event['identity'],
                    'node_id'=>$host->id, 'user_id'=>$user->id, 'closed_at'=>$now, 'expires_at'=>$now]);
            }
            return $this->deny('unknown');
        }
        if (!$session) {
            if (!$available || !$owned || !$validProfile) return $this->deny('unavailable');
            $session = (object) ['id'=>$id, 'identity'=>$event['identity'], 'node_id'=>$host->id,
                'user_id'=>$user->id, 'device'=>$profile->device, 'uploaded'=>0, 'downloaded'=>0,
                'generation'=>$this->cycle($user), 'durable'=>(bool)$serial, 'ceiling'=>0,
                'serial'=>0, 'expires_at'=>$now+self::PRESENCE_SECONDS, 'closed_at'=>null];
        }
        $fresh = !$sessions->has($id);
        $legacyExpired = !$session->durable && $session->expires_at <= $now;
        $generation = $this->cycle($user);
        $sameCycle = $session->generation !== null && (int)$session->generation === $generation
            && (int)($event['generation'] ?? $generation) === $generation;
        if (!$fresh && ($kind !== 'connect' || $session->durable)) {
            $up = max(0, (int)$event['up'] - $session->uploaded);
            $down = max(0, (int)$event['down'] - $session->downloaded);
            $session->uploaded += $up;
            $session->downloaded += $down;
            $settle = $owned || (!$fresh && $user->service_type === 'openvpn');
            if ($settle && $sameCycle && ($up || $down)) {
                $user->u += $up;
                $user->d += $down;
                $balances[$user->id] = $user;
            }
            // Like V2Ray, keep confirmed late usage in history without
            // charging the new subscription for a previous cycle.
            if ($settle && $session->generation !== null && (int) $session->generation <= $generation
                && (int) ($event['generation'] ?? $session->generation) === (int) $session->generation) {
                $daily->add((int) $user->id, $up, $down);
            }
        }
        if ($owned && ($validProfile || !$fresh) && !$user->banned && !OpenVpnService::activeAccount($user)) {
            // Reservation activation re-reads the balance and can reset this cycle.
            if (isset($balances[$user->id])) {
                $this->writeBalances([$user->id => $user], $now);
                unset($balances[$user->id]);
            }
            if (app(SubscriptionReservationService::class)->activateIfDue((int)$user->id)) {
                $user = DB::table('v2_user')->find($user->id);
                $users->put($user->id, $user);
            }
        }

        $limit = OpenVpnService::deviceLimit($user);
        $others = $sessions->filter(fn ($s) => $s->id !== $id && $s->user_id == $user->id && !$s->closed_at
            && ($s->durable || $s->expires_at > $now));
        $reason = match (true) {
            $kind === 'close' => 'closed',
            !$available || !$owned => 'unavailable',
            !$validProfile => 'rotated',
            (bool)$user->banned => 'banned',
            $profile->device > $limit => 'device',
            !OpenVpnService::activeAccount($user) => $user->expired_at && $user->expired_at <= $now ? 'expired' : 'quota',
            $legacyExpired => 'stale',
            // Device numbers are local to a country. Keep the global limit and
            // reuse the host's deferred handoff when a foreign slot is closing.
            $others->contains(fn ($s) => $s->identity === $profile->identity ||
                ($s->device == $profile->device && (empty($user->vpn_countries) || $nodes->contains($s->node_id)))) => 'duplicate',
            $fresh && !empty($user->vpn_countries) && $others->count() >= $limit &&
                $others->contains(fn ($s) => !$nodes->contains($s->node_id)) => 'duplicate',
            $fresh && $others->count() >= $limit => 'capacity',
            $fresh && $others->contains(fn ($s) => (bool)$s->durable !== (bool)$serial) => 'upgrading',
            default => null,
        };
        if ($fresh && $reason) return $this->deny($reason);
        $session->serial = $serial;
        $session->device ??= $profile?->device;
        $session->durable = $session->durable || ($serial && !$legacyExpired && !$reason);
        $speed = max(0, min(10000, (int)$user->speed_limit));
        $rate = $speed ? intdiv($speed * 1000, 1 + $others->count()) : 0;
        $reply = ['allowed'=>true, 'speed_kbps'=>$rate];
        if (!$reason && $session->durable) {
            $used = $session->uploaded + $session->downloaded;
            $remaining = max(0, (int)$user->transfer_enable - $user->u - $user->d);
            $held = $others->sum(fn ($s) => $s->generation == $this->cycle($user)
                ? max(0, $s->ceiling - $s->uploaded - $s->downloaded) : 0);
            // Outstanding bytes stay reserved until the host acknowledges a lower ceiling.
            $reserved = $session->generation == $this->cycle($user) ? $session->ceiling : 0;
            if (isset($event['ceiling']) && $sameCycle) $reserved = min($reserved, (int)$event['ceiling']);
            $share = min(max(0, $remaining - $held), max(1, intdiv($remaining, $limit)));
            if (!$share) $reason = 'quota_reserved';
            if ($fresh && $reason) return $this->deny($reason);
            $session->ceiling = max($reserved, $used + $share);
            $reply += ['ceiling'=>$used + $share, 'generation'=>$this->cycle($user),
                'expires'=>(int)$user->expired_at, 'device_limit'=>$limit,
                'release'=>$kind === 'idle' && ($nodes->count() > 1 || $limit > 1 || !empty($user->vpn_countries))];
        }
        if (!$reason) $session->generation = $this->cycle($user);
        // Presence expiry is deliberately independent of offline ownership.
        $session->expires_at = !$reason && $kind !== 'idle' ? $now+self::PRESENCE_SECONDS : $now;
        if ($kind === 'close' || ($reason && !$session->durable)) $session->closed_at = $now;
        if ($fresh) {
            $created[] = (array)$session;
            $sessions->put($id, $session);
        } else {
            $changed[] = (array)$session;
        }
        return $reason ? $this->deny($reason) : $reply;
    }
}
