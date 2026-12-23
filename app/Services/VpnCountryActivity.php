<?php

namespace App\Services;

use Illuminate\Support\Facades\{Cache, DB};

/**
 * Reconcile activity at normal policy publication time, not at download time.
 * A missing or stale sample is not evidence of concurrent use. The separate
 * accounting, expiry, entitlement and per-host limits always remain in force.
 */
final class VpnCountryActivity
{
    private const GRACE = 15;
    private const SAMPLE_MAX_AGE = 30;
    private const HOLD_TTL = 180;
    private ?array $samples = null;
    private array $previous = [];
    private array $next = [];
    private readonly bool $profiles;

    public function __construct(private readonly string $kind, private readonly int $instance)
    {
        $this->profiles = in_array($kind, ['wireguard','outline'], true);
    }

    private static function key(string $kind, int $instance): string
    {
        return "vpn:country:v2:$kind:$instance";
    }

    // Called only after validation and successful publication of a poll. Count
    // protocols expose totals, not session IDs: retain the oldest occupied slots.
    public static function observe(string $kind, int $id, array $values, int $sample): void
    {
        $key = self::key($kind, $id);
        $prior = Cache::get($key);
        if ($prior === null || ($prior['at'] ?? 0) > $sample) return;
        $profiles = in_array($kind, ['wireguard','outline'], true);
        $old = $sample - ($prior['at'] ?? 0) <= self::SAMPLE_MAX_AGE ? ($prior['starts'] ?? []) : [];
        $starts = [];
        foreach ($values as $identity => $value) {
            if ($value <= 0) continue;
            if ($profiles) {
                $starts[$identity] = $old[$identity] ?? $sample;
            } else {
                // Store count changes as runs. Even a large unlimited account
                // never allocates one timestamp per connection.
                $runs = [];
                $last = 0;
                foreach ($old[$identity] ?? [] as [$count,$start]) {
                    $last = min($count,$value);
                    $runs[] = [$last,$start];
                    if ($last === $value) break;
                }
                if ($last < $value) $runs[] = [$value,$sample];
                $starts[$identity] = $runs;
            }
        }
        if (!$starts && !$old && empty($prior['starts'])) return;
        Cache::put($key, ['at'=>$sample,'starts'=>$starts], self::HOLD_TTL);
    }

    private function load(): array
    {
        [$table,$counter,$identity,$age] = match ($this->kind) {
            'wireguard' => ['speedbox_wireguard_peers','last_activity_at','public_key',ManagedVpnOnline::WIREGUARD_ACTIVITY_WINDOW],
            'outline' => ['speedbox_outline_profiles','last_seen_at','identity',ManagedVpnOnline::OUTLINE_STALE_AFTER],
            'anyconnect' => ['speedbox_anyconnect_accounts','online','user_id',0],
            'ipsec' => ['speedbox_ipsec_accounts','online','user_id',0],
        };
        $eligible = DB::table($table.' as src')->join('v2_user as u','u.id','=','src.user_id')
            ->where('src.instance_id',$this->instance)->whereNotNull('u.vpn_countries')->select('src.user_id');
        $now = now()->timestamp;
        $query = DB::table($table.' as p')->whereIn('p.user_id',$eligible)
            ->where("p.$counter",'>',$age ? $now-$age : 0);
        if ($this->kind === 'wireguard') $query->where('p.enabled',1);
        $fields = ['p.user_id','p.instance_id',"p.$counter as activity","p.$identity as slot"];
        if ($age) $fields[] = 'p.id';
        $rows = $query->get($fields);
        $local = self::key($this->kind,$this->instance);
        $keys = [$this->instance=>$local];
        foreach ($rows as $row) $keys[$row->instance_id] ??= self::key($this->kind,$row->instance_id);
        $history = Cache::many([...array_values($keys), $local.':hold']);
        $this->previous = $history[$local.':hold'] ?? [];
        // Start tracking only instances participating in multi-country plans.
        foreach ($keys as $key) {
            if (!isset($history[$key])) Cache::add($key, ['at'=>0,'starts'=>[]], self::HOLD_TTL);
        }
        $result = [];
        foreach ($rows as $row) {
            $id = (int)$row->instance_id;
            $record = $history[$keys[$id]] ?? [];
            $at = $record['at'] ?? 0;
            $sample = $at >= $now-self::SAMPLE_MAX_AGE ? ($record['starts'][$row->slot] ?? null) : null;
            $uid = (int)$row->user_id;
            if ($this->profiles) {
                $result[$uid][$id][] = [$sample ?? $now,$id,(int)$row->id,1,min((int)$row->activity,$at)];
            } else {
                $prior = 0;
                foreach ($sample ?? [] as [$count,$start]) {
                    $end = min((int)$row->activity,$count);
                    if ($end > $prior) $result[$uid][$id][] = [$start,$id,$prior,$end-$prior,$at];
                    $prior = $end;
                    if ($end >= $row->activity) break;
                }
                if ($prior < $row->activity) $result[$uid][$id][] = [$now,$id,$prior,$row->activity-$prior,0];
            }
        }
        return $result;
    }

    // A denied profile disappears from the next online report. Preserve the
    // decision only while the very same winning episodes still occupy the limit.
    public function finish(): void
    {
        if ($this->samples === null || (!$this->previous && !$this->next)) return;
        $key = self::key($this->kind,$this->instance).':hold';
        if ($this->next) Cache::put($key,$this->next,self::HOLD_TTL);
        else Cache::forget($key);
    }

    // A configured 0 means unlimited. Keep that plan setting independent
    // of the live country share so a handoff is not an account edit.
    public static function speedFields(?object $user, ?array $shared, string $field = 'speed'): array
    {
        $mbps = (int) ($user->speed_limit ?? 0);
        $fields = [$field => $mbps];
        if ($mbps > 0 && !empty($user->vpn_countries)) {
            $fields['speed_kbps'] = $shared['speed_kbps'] ?? $mbps * 1000;
        }
        return $fields;
    }

    public function forAccount(object $user): ?array
    {
        if (empty($user->vpn_countries)) return null;
        $this->samples ??= $this->load();
        $uid = $user->user_id ?? $user->id;
        $active = $this->samples[$uid] ?? [];
        if (!$active) return null;
        $slots = [];
        foreach (VpnCountries::ids($user) as $id) {
            foreach ($active[$id] ?? [] as $slot) $slots[] = $slot;
        }
        if (!$slots) return null;
        // First observation, then a stable tie-break for indistinguishable polls.
        sort($slots, SORT_REGULAR);
        $limit = $this->profiles ? max(1,(int)$user->device_limit) : (int)$user->device_limit;
        $remaining = $limit ?: PHP_INT_MAX;
        $winners = $blocked = $shares = [];
        $here = 0;
        $proof = PHP_INT_MAX;
        $excess = false;
        foreach ($slots as [$start,$id,$slot,$count,$last]) {
            $accepted = min($remaining,$count);
            $remaining -= $accepted;
            if ($accepted) {
                $winners[] = [$id,$slot,$start,$accepted];
                $proof = min($proof,$last);
            }
            $local = $id === $this->instance;
            // Temporary overlap while switching countries is allowed. A stale
            // heartbeat from the old country must never evict the new one.
            if ($count > $accepted && $proof >= $start + self::GRACE && $last >= $start + self::GRACE) {
                if ($local) {
                    $excess = true;
                    if ($this->profiles) $blocked[$slot] = true;
                }
            } else {
                $accepted = $count;
            }
            if ($accepted) $shares[$id] = true;
            if ($local) $here += $accepted;
        }
        $prev = $this->previous[$uid] ?? null;
        if (!$remaining && $prev && $prev['winners'] === $winners) {
            $blocked += $prev['blocked'];
            $excess = true;
        }
        if ($excess) $this->next[$uid] = ['winners'=>$winners,'blocked'=>$blocked];
        $n = count($shares);
        $kbps = 1000 * (int)($user->speed_limit ?? 0);
        $bytes = max(0,(int)$user->transfer_enable - (int)$user->u - (int)$user->d);
        if ($n > 1 && $here) {
            ksort($shares,SORT_NUMERIC);
            $rank = array_search($this->instance, array_keys($shares), true);
            $bytes = intdiv($bytes,$n) + (int)($rank < $bytes % $n);
            if ($kbps) {
                $kbps = intdiv($kbps, $n) + (int)($rank < $kbps % $n);
            }
        }
        return [
            'blocked'=>$blocked, 'bytes'=>$bytes, 'speed_kbps'=>$kbps,
            'connections'=>$limit ? max(1,$remaining+$here) : 0,
            'full'=>$excess && !$here,
        ];
    }
}
