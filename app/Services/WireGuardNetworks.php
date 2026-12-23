<?php

namespace App\Services;

use App\Models\{AnyConnectInstance, IpsecInstance, OpenVpnNode, VpnOperation, WireGuardInstance};
use Illuminate\Support\Facades\Schema;

final class WireGuardNetworks
{
    /** Called with the corresponding managed server rows locked. */
    public static function used(array $servers, ?int $except = null, ?int $exceptAnyConnect = null, ?int $exceptIpsec = null): array
    {
        $servers = array_map('intval', $servers);
        $used = [];
        foreach ([WireGuardInstance::class, AnyConnectInstance::class, OpenVpnNode::class] as $model) {
            if (!Schema::hasTable((new $model)->getTable())) continue;
            $rows = $model::where(fn ($q) => $q->whereIn('managed_server_id',$servers)
                ->orWhereIn('ingress_server_id',$servers))
                ->when($except && $model === WireGuardInstance::class, fn ($q) => $q->whereKeyNot($except))
                ->when($exceptAnyConnect && $model === AnyConnectInstance::class, fn ($q) => $q->whereKeyNot($exceptAnyConnect))
                ->get(['managed_server_id','ingress_server_id','network','link_network']);
            foreach ($rows as $row) {
                if (in_array((int) $row->managed_server_id,$servers,true)) $used[] = $row->network;
                if ($row->ingress_server_id) $used[] = $row->link_network;
            }
        }
        if (Schema::hasTable((new IpsecInstance)->getTable())) {
            foreach (IpsecInstance::whereIn('managed_server_id',$servers)
                ->when($exceptIpsec, fn ($q) => $q->whereKeyNot($exceptIpsec))->get(['ike_network','l2tp_network']) as $row) {
                $used[] = $row->ike_network;
                $used[] = $row->l2tp_network;
            }
        }
        // A queued transfer still points at the source until cutover.
        if (Schema::hasTable((new VpnOperation)->getTable()) && Schema::hasColumn('speedbox_vpn_operations','transfer_context')) {
            $moves = VpnOperation::where('action','transfer')->whereIn('status',['queued','running'])
                ->whereIn('service_type',['anyconnect','wireguard','ipsec'])->get();
            foreach ($moves as $move) {
                if ($move->service_type === 'wireguard' && $move->instance_id == $except) continue;
                if ($move->service_type === 'anyconnect' && $move->instance_id == $exceptAnyConnect) continue;
                $target = $move->transfer_context['settings'] ?? [];
                $exit = in_array((int) ($target['managed_server_id'] ?? 0),$servers,true);
                if ($move->service_type === 'ipsec') {
                    if ($exit && $move->instance_id != $exceptIpsec) {
                        $used[] = $target['ike_network'] ?? null;
                        $used[] = $target['l2tp_network'] ?? null;
                    }
                    continue;
                }
                if ($exit) $used[] = $target['network'] ?? null;
                if ($exit || in_array((int) ($target['ingress_server_id'] ?? 0),$servers,true)) {
                    $used[] = $target['link_network'] ?? null;
                }
            }
        }
        return array_values(array_unique(array_filter($used)));
    }

    public static function available(string $candidate, array $used): bool
    {
        [$address,$bits] = explode('/', $candidate);
        foreach (array_filter($used) as $other) {
            [$ip,$prefix] = array_pad(explode('/', $other),2,32);
            $shift = 32 - min((int) $bits, (int) $prefix);
            if ((ip2long($ip) >> $shift) === (ip2long($address) >> $shift)) return false;
        }
        return true;
    }

    public static function check(array $data, ?int $except): void
    {
        $servers = [(int) $data['managed_server_id']];
        abort_unless(self::available($data['network'], self::used($servers, $except)),422,'شبکه داخلی با شبکه دیگری روی سرور خروجی تداخل دارد.');
        if (!empty($data['ingress_server_id'])) {
            $servers[] = (int) $data['ingress_server_id'];
            abort_unless(self::available($data['link_network'], [...self::used($servers,$except), $data['network']]),
                422,'شبکه ارتباطی با یکی از شبکه‌های سرور تداخل دارد.');
        }
    }
}
