<?php

namespace App\Services;

use App\Models\SmartDnsInstance;
use Illuminate\Support\Facades\DB;

final class SmartDnsNetworkBinding
{
    public const TABLE = 'speedbox_smart_dns_networks';
    // Maximum signed ordinary lease, plus the clock tolerance on the old host.
    private const DRAIN_SECONDS = 3610;

    public static function host(SmartDnsInstance $host): string
    {
        return $host->owner_id.':'.$host->managed_server_id;
    }

    public static function servingHosts(SmartDnsInstance $service): array
    {
        $edge = $service->ingress;
        if (!$edge) return [self::host($service)];
        $managed = !empty($service->configuration['managed_tunnel']);
        $edgeOnly = $managed ? !$service->dns_secondary :
            (!empty($service->configuration['relay_address']) && $service->doh_host === $edge->doh_host);
        return $edgeOnly ? [self::host($edge)] : [self::host($service), self::host($edge)];
    }

    private static function history(array $serving, ?string $stored): array
    {
        $now = time();
        $history = array_fill_keys($serving, 0);
        foreach (json_decode($stored ?? '{}', true, flags: JSON_THROW_ON_ERROR) as $key => $until) {
            if (!isset($history[$key]) && (!$until || $until > $now)) {
                $history[$key] = $until ?: $now + self::DRAIN_SECONDS;
            }
        }
        return $history;
    }

    public static function rememberTopology(SmartDnsInstance $service): void
    {
        $serving = self::servingHosts($service->unsetRelation('ingress'));
        DB::table(self::TABLE)->whereIn('user_id', DB::table('v2_user')->where('smart_dns_instance_id', $service->id)->select('id'))
            ->select('user_id')->chunkById(200, function ($rows) use ($serving) {
                foreach ($rows as $item) {
                    DB::transaction(function () use ($item, $serving) {
                        $query = DB::table(self::TABLE)->where('user_id', $item->user_id);
                        if ($row = $query->lockForUpdate()->first()) {
                            $history = self::history($serving, $row->hosts);
                            if (json_decode($row->hosts, true, flags: JSON_THROW_ON_ERROR) != $history) {
                                $query->update(['hosts' => json_encode($history)]);
                            }
                        }
                    }, 3);
                }
            }, 'user_id');
    }

    // The caller holds the subscription and service locks throughout registration.
    public static function register(int $subject, string $address, SmartDnsInstance $service): void
    {
        $hosts = self::servingHosts($service);
        $row = DB::table(self::TABLE)->where('user_id', $subject)->lockForUpdate()->first();
        $waiting = $row && $row->deadline > time() ? json_decode($row->waiting, true, flags: JSON_THROW_ON_ERROR) : [];
        $history = self::history($hosts, $row->hosts ?? null);
        $deadline = $row ? (int) $row->deadline : 0;
        if ($row && $row->address !== $address && count($history) > 1) {
            $waiting = array_values(array_unique(array_merge($waiting, array_keys($history))));
            $deadline = time() + self::DRAIN_SECONDS;
        }
        DB::table(self::TABLE)->updateOrInsert(['user_id' => $subject], ['address' => $address,
            'hosts' => json_encode($history), 'waiting' => json_encode($waiting), 'deadline' => $waiting ? $deadline : 0,
            'generation' => bin2hex(random_bytes(16))]);
    }

    public static function pending(SmartDnsInstance $host): array
    {
        $key = self::host($host);
        $tickets = [];
        foreach (DB::table(self::TABLE)->where('deadline', '>', time())->get(['user_id', 'generation', 'waiting']) as $row) {
            if (in_array($key, json_decode($row->waiting, true, flags: JSON_THROW_ON_ERROR), true)) {
                $tickets[$row->user_id] = $row->generation;
            }
        }
        return $tickets;
    }

    public static function acknowledge(SmartDnsInstance $host, array $tickets): void
    {
        $key = self::host($host);
        foreach ($tickets as $subject => $generation) {
            DB::transaction(function () use ($key, $subject, $generation) {
                $query = DB::table(self::TABLE)->where('user_id', $subject)->where('generation', $generation);
                $row = $query->lockForUpdate()->first();
                if (!$row) return;
                $waiting = array_values(array_diff(json_decode($row->waiting, true, flags: JSON_THROW_ON_ERROR), [$key]));
                $query->update(['waiting' => json_encode($waiting), 'deadline' => $waiting ? $row->deadline : 0]);
            }, 3);
        }
    }
}
