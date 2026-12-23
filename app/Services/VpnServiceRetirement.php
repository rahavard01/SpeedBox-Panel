<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class VpnServiceRetirement
{
    private const INSTANCE_COLUMNS = [
        'wireguard' => 'wireguard_instance_id',
        'anyconnect' => 'anyconnect_instance_id',
        'openvpn' => 'openvpn_instance_id',
        'outline' => 'outline_instance_id',
        'smartdns' => 'smart_dns_instance_id',
        'ipsec' => 'ipsec_instance_id',
    ];

    private function linked(string $table,string $column,int $id)
    {
        $query = DB::table($table);
        if ($column === 'smart_dns_instance_id' || !DB::getSchemaBuilder()->hasColumn($table,'vpn_countries')) {
            return $query->where($column,$id);
        }
        return $query->whereNotNull($column)->where(fn ($q) => $q->where($column,$id)->orWhereJsonContains('vpn_countries',$id));
    }

    public function assertDeletable(string $type, int $instanceId): void
    {
        $column = self::INSTANCE_COLUMNS[$type] ?? null;
        abort_unless($column, 422, 'نوع سرویس VPN معتبر نیست.');

        if (DB::getSchemaBuilder()->hasTable('speedbox_subscription_reservations')) {
            $pending = DB::table('speedbox_subscription_reservations')->whereNotNull('reserved_user_id')
                ->where('state','reserved')->whereNotNull("snapshot->update->{$column}");
            foreach ($pending->select('snapshot')->cursor() as $row) {
                $next = json_decode($row->snapshot,true,512,JSON_THROW_ON_ERROR)['update'];
                $ids = $next['vpn_countries'] ?? [];
                if (is_string($ids)) $ids = json_decode($ids,true,512,JSON_THROW_ON_ERROR);
                abort_if((int)$next[$column] === $instanceId || in_array($instanceId,$ids,true),
                    422,'این سرویس رزرو فعال دارد.');
            }
        }

        $subscriptions = app(SubscriptionReservationService::class);
        foreach ($this->linked('v2_user',$column,$instanceId)->orderBy('id')->get() as $account) {
            abort_unless($subscriptions->ended($account), 422, 'این سرویس اکانت فعال دارد؛ ابتدا اکانت‌های فعال را منتقل یا پایان دهید.');
            $subscriptions->assertAvailable($account);
        }
    }

    public function retire(string $type, int $instanceId): void
    {
        $column = self::INSTANCE_COLUMNS[$type] ?? null;
        abort_unless($column, 422, 'نوع سرویس VPN معتبر نیست.');

        $this->assertDeletable($type, $instanceId);

        $accounts = $this->linked('v2_user',$column,$instanceId)->orderBy('id')->lockForUpdate()->get();
        $plans = $this->linked('v2_plan',$column,$instanceId)->orderBy('id')->lockForUpdate()->get();
        $planIds = $plans->filter(fn ($p)=>empty($p->vpn_countries))->pluck('id');
        foreach (['v2_plan'=>$plans,'v2_user'=>$accounts] as $table=>$rows) {
            foreach ($rows as $row) {
                if (empty($row->vpn_countries)) continue;
                $keep = array_values(array_diff(VpnCountries::ids($row),[$instanceId]));
                DB::table($table)->where('id',$row->id)->update([
                    $column=>$keep[0] ?? null, 'vpn_countries'=>count($keep)>1 ? json_encode($keep) : null,
                ]);
            }
        }

        foreach ($accounts as $account) {
            AccountIdentityOperations::audit($account, null, 'vpn_service_retired', [
                'service_type' => $type,
                'instance_id' => $instanceId,
            ]);
        }

        if ($type === 'wireguard') {
            if (DB::getSchemaBuilder()->hasTable('speedbox_wg_country_slots')) {
                DB::table('speedbox_wg_country_slots')->where('instance_id', $instanceId)->delete();
            }
            DB::table('speedbox_wireguard_peers')->where('instance_id', $instanceId)->delete();
        } elseif ($type === 'anyconnect') {
            DB::table('speedbox_anyconnect_accounts')->where('instance_id', $instanceId)->delete();
            if (DB::getSchemaBuilder()->hasTable('speedbox_anyconnect_final_usage')) {
                DB::table('speedbox_anyconnect_final_usage')->where('instance_id', $instanceId)->delete();
            }
        } elseif ($type === 'outline') {
            if (DB::getSchemaBuilder()->hasTable('speedbox_outline_final_usage')) {
                DB::table('speedbox_outline_final_usage')->where('instance_id', $instanceId)->delete();
            }
            DB::table('speedbox_outline_profiles')->where('instance_id', $instanceId)->delete();
        } elseif ($type === 'smartdns') {
            DB::table('speedbox_smart_dns_accounts')->where('instance_id', $instanceId)->delete();
            DB::table('speedbox_smart_dns_ingress_accounts')->where('instance_id', $instanceId)
                ->orWhereIn('user_id', $accounts->pluck('id'))->delete();
        } elseif ($type === 'ipsec') {
            if (DB::getSchemaBuilder()->hasTable('speedbox_ipsec_final_usage')) {
                DB::table('speedbox_ipsec_final_usage')->where('instance_id', $instanceId)->delete();
            }
            DB::table('speedbox_ipsec_accounts')->where('instance_id', $instanceId)->delete();
        } else {
            $nodeIds = DB::table('speedbox_openvpn_nodes')->where('instance_id', $instanceId)->pluck('id');
            if ($nodeIds->isNotEmpty()) DB::table('speedbox_openvpn_sessions')->whereIn('node_id', $nodeIds)->delete();
            DB::table('speedbox_openvpn_profiles')->where('instance_id', $instanceId)->delete();
        }

        DB::table('v2_user')->where($column, $instanceId)->update([$column => null, 'updated_at' => time()]);
        if ($planIds->isNotEmpty()) {
            DB::table('panel_plan')->whereIn('v2_plan_id', $planIds)->update(['enable' => 0]);
            DB::table('v2_plan')->whereIn('id', $planIds)->update([$column => null]);
        }
    }
}
