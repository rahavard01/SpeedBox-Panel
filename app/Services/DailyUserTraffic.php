<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class DailyUserTraffic
{
    private array $deltas = [];

    // One accumulator per accounting transaction, including each retry.
    // Only pass bytes already validated against that service's counters.
    public function add(int $userId, int $upload, int $download): void
    {
        if ($upload < 0 || $download < 0) {
            throw new \InvalidArgumentException('Traffic increments must be non-negative.');
        }
        if (!$upload && !$download) return;

        $this->deltas[$userId] ??= [0, 0];
        $this->deltas[$userId][0] += $upload;
        $this->deltas[$userId][1] += $download;
    }

    public function flush(?int $timestamp = null): void
    {
        if (!$this->deltas) return;

        // Cumulative counters have no per-byte timestamps. Use the accounting
        // day, never an estimate based on the subscription's existing balance.
        $at = $timestamp ?? now()->timestamp;
        $day = CarbonImmutable::createFromTimestamp($at, 'Asia/Tehran')->startOfDay()->timestamp;
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        ksort($this->deltas, SORT_NUMERIC);
        foreach (array_chunk($this->deltas, 100, true) as $chunk) {
            $rows = [];
            foreach ($chunk as $userId => [$up, $down]) {
                $rows[] = [
                    'user_id' => $userId, 'server_rate' => 1, 'record_at' => $day, 'record_type' => 'd',
                    'u' => $up, 'd' => $down, 'created_at' => $at, 'updated_at' => $at,
                ];
            }
            DB::table('v2_stat_user')->upsert($rows, ['server_rate', 'user_id', 'record_at', 'record_type'], [
                'u' => DB::raw($mysql ? 'u + VALUES(u)' : 'v2_stat_user.u + excluded.u'),
                'd' => DB::raw($mysql ? 'd + VALUES(d)' : 'v2_stat_user.d + excluded.d'),
                'updated_at' => $at,
            ]);
        }
        $this->deltas = [];
    }

    public static function forEmail(string $email, int $perPage, int $page): LengthAwarePaginator
    {
        // Derive Tehran dates from epoch seconds independently of the SQL session timezone.
        $date = DB::connection()->getDriverName() === 'sqlite'
            ? "DATE(s.record_at, 'unixepoch', '+210 minutes')"
            : "DATE(TIMESTAMPADD(SECOND, s.record_at + 12600, '1970-01-01 00:00:00'))";

        $daily = DB::table('v2_stat_user as s')
            ->join('v2_user as u', 'u.id', '=', 's.user_id')
            ->where('u.email', $email)
            ->where('s.record_type', 'd')
            ->selectRaw("$date as day, SUM(s.u) as upload, SUM(s.d) as download,
                SUM(s.u + s.d) as total, MAX(s.server_rate) as server_rate")
            ->groupBy('day');

        return DB::query()->fromSub($daily, 'x')->orderByDesc('day')->paginate($perPage, ['*'], 'page', $page);
    }
}
