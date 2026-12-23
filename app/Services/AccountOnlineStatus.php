<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AccountOnlineStatus
{
    public function summary(?string $partnerCode = null): array
    {
        $managed = $this->managedCounts(partnerCode: $partnerCode);
        $pairs = DB::table('speedbox_connection_leases as leases')
            ->whereIn('leases.user_id', $this->v2RayAccounts($partnerCode)->select('id'))
            ->where('leases.expires_at', '>', time())
            ->select('leases.user_id', 'leases.source_ip')->distinct();
        if ($managed) $pairs->whereIntegerNotInRaw('leases.user_id', array_keys($managed));
        $totals = DB::query()->fromSub($pairs, 'active_pairs')
            ->selectRaw('COUNT(DISTINCT user_id) AS users_online, COUNT(*) AS ips_online')->first();

        return [
            'users' => (int) $totals->users_online + count($managed),
            'ips' => (int) $totals->ips_online + array_sum($managed),
        ];
    }

    private function v2RayAccounts(?string $partnerCode = null): Builder
    {
        $query = DB::table('v2_user')->where(fn (Builder $type) => $type
            ->where('service_type', 'v2ray')->orWhereNull('service_type'));
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode);

        return $query;
    }

    private function managedCounts(?array $ids = null, ?string $partnerCode = null, ?array &$unknown = null): array
    {
        return $this->wireguardCounts($partnerCode, $ids) + $this->anyConnectCounts($partnerCode)
            + $this->openVpnCounts($partnerCode) + $this->ipsecCounts($partnerCode, $ids)
            + $this->outlineCounts($ids, $partnerCode) + SmartDnsPresence::counts($ids, $partnerCode, $unknown);
    }

    /** One ownership-scoped snapshot for filters, independent of pagination. */
    public function presenceIndex(?string $partnerCode): array
    {
        $unknown = [];
        $online = $this->managedCounts(null, $partnerCode, $unknown);
        $leased = DB::table('speedbox_connection_leases')
            ->whereIn('user_id', $this->v2RayAccounts($partnerCode)->select('id'))
            ->where('expires_at', '>', time())->distinct()->pluck('user_id');
        return ['online' => array_merge(array_keys($online), $leased->map(fn ($id) => (int) $id)->all()),
            'unknown' => array_keys($unknown)];
    }

    private function wireguardPeers(): Builder
    {
        return DB::table('speedbox_wireguard_peers as p')
            ->join('v2_user', 'v2_user.id', '=', 'p.user_id')
            ->join('speedbox_wireguard_instances as i', 'i.id', '=', 'p.instance_id')
            ->where('v2_user.service_type', 'wireguard')
            ->tap(fn ($q) => VpnCountries::scope($q,'v2_user.wireguard_instance_id','i.id'))
            ->where('i.enabled', 1)->whereIn('i.status', ManagedVpnOnline::WIREGUARD_STATES);
    }

    private function wireguardCounts(?string $partnerCode = null, ?array $ids = null): array
    {
        $q = $this->wireguardPeers()->where('p.enabled', 1)
            ->where('p.last_activity_at', '>', time() - ManagedVpnOnline::WIREGUARD_ACTIVITY_WINDOW)
            ->where('v2_user.banned', 0)->whereRaw('(v2_user.u+v2_user.d)<v2_user.transfer_enable');
        SubscriptionValidity::whereUnexpired($q, 'v2_user.expired_at');
        if ($ids !== null) $q->whereIn('p.user_id', $ids);
        if ($partnerCode !== null) PanelAccountOwnership::scope($q, $partnerCode);
        return $q->select('p.user_id')->selectRaw('COUNT(*) AS total')->groupBy('p.user_id')
            ->pluck('total', 'p.user_id')->map(fn ($n) => (int) $n)->all();
    }

    /** Only pass the page of accounts already authorized by the controller. */
    public function onlineRows(\Illuminate\Support\Collection $accounts): array
    {
        [$wg, $other] = $accounts->partition(fn ($user) => $user->service_type === 'wireguard');
        [$ipsec, $other] = $other->partition(fn ($user) => in_array($user->service_type, \App\Models\IpsecInstance::PROTOCOLS, true));
        [$outline, $other] = $other->partition(fn ($user) => $user->service_type === 'outline');
        $unknown = [];
        $lastSeen = [];
        $counts = $this->counts($other->pluck('id')->all(), $unknown, $lastSeen);
        $display = [];
        foreach ($accounts as $account) {
            if (($account->service_type ?? 'v2ray') !== 'v2ray') continue;
            $display[$account->id] = ['v2ray_last_seen_at' => max((int) ($account->v2ray_last_seen_at ?? 0),
                $lastSeen[$account->id] ?? 0)];
        }
        if ($outline->isNotEmpty()) {
            $ids = $outline->pluck('id')->all();
            $counts += $this->outlineCounts($ids);
            // One statement reads billed usage and the corresponding per-key
            // baselines. Only the unsettled deltas are added for display.
            $rows = DB::table('speedbox_outline_profiles as p')
                ->join('v2_user as u', 'u.id', '=', 'p.user_id')
                ->join('speedbox_outline_instances as i', 'i.id', '=', 'p.instance_id')
                ->tap(fn ($q) => VpnCountries::scope($q,'u.outline_instance_id','i.id'))->where('u.service_type','outline')
                ->whereIn('p.user_id',$ids)
                ->get(['p.user_id','p.instance_id','i.managed_server_id','p.identity','p.uploaded','p.downloaded',
                    'u.u','u.d','u.reset_count']);
            $keys = $rows->map(fn ($r) => ManagedVpnOnline::outlineKey($r->instance_id, $r->managed_server_id))->unique()->values()->all();
            $samples = $keys ? \Illuminate\Support\Facades\Cache::many($keys) : [];
            foreach ($rows as $row) {
                $display[$row->user_id] ??= ['usage_bytes'=>(int) $row->u + (int) $row->d, 'usage_reset'=>(int) $row->reset_count];
                $sample = $samples[ManagedVpnOnline::outlineKey($row->instance_id, $row->managed_server_id)] ?? [];
                $display[$row->user_id]['usage_bytes'] += max(0, ($sample[$row->identity] ?? 0) - $row->uploaded - $row->downloaded);
            }
        }
        if ($ipsec->isNotEmpty()) {
            $counts += $this->ipsecCounts(null, $ipsec->pluck('id')->all(), $display);
        }
        if ($wg->isNotEmpty()) {
            $ids = $wg->pluck('id')->all();
            $counts += $this->wireguardCounts(ids: $ids);
            // Read the billed user total and all its peer baselines in ONE
            // statement. A concurrent sync must never contribute the delta twice.
            $columns = ['p.user_id', 'i.id', 'i.managed_server_id', 'v2_user.u', 'v2_user.d', 'v2_user.reset_count'];
            $rows = $this->wireguardPeers()->whereIn('p.user_id', $ids)
                ->select($columns)->selectRaw('SUM(p.rx_total + p.tx_total) AS settled')
                ->groupBy(...$columns)->get();
            $keys = $rows->map(fn ($r) => ManagedVpnOnline::usageKey($r->id, $r->managed_server_id))->unique()->values()->all();
            $samples = $keys ? \Illuminate\Support\Facades\Cache::many($keys) : [];
            foreach ($rows as $row) {
                $sample = $samples[ManagedVpnOnline::usageKey($row->id, $row->managed_server_id)] ?? [];
                $total = $sample[$row->user_id] ?? 0;
                $pending = max(0, (int) $total - (int) $row->settled);
                $display[$row->user_id] = [
                    'usage_bytes' => ($display[$row->user_id]['usage_bytes'] ?? ((int)$row->u + (int)$row->d)) + $pending,
                    'usage_reset' => (int) $row->reset_count,
                ];
            }
        }
        return $accounts->map(fn ($user) => [
            'id' => (int) $user->id, 'online_count' => isset($unknown[$user->id]) ? null : ($counts[$user->id] ?? 0),
            'device_limit' => $user->device_limit === null ? null : (int) $user->device_limit,
        ] + ($user->service_type === 'smartdns' ? ['t' => (int) ($user->t ?? 0)] : ($display[$user->id] ?? [])))->values()->all();
    }

    private function anyConnectCounts(?string $partnerCode = null): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('speedbox_anyconnect_accounts')) return [];
        $query = DB::table('speedbox_anyconnect_accounts as ac')->join('v2_user', 'v2_user.id', '=', 'ac.user_id')
            ->join('speedbox_anyconnect_instances as i', 'i.id', '=', 'ac.instance_id')
            ->where('v2_user.service_type', 'anyconnect')->tap(fn ($q) => VpnCountries::scope($q,'v2_user.anyconnect_instance_id','i.id'))
            ->where('i.enabled', true)->where('i.status', 'ready')->where('i.last_synced_at', '>', now()->subMinutes(3))
            ->where('ac.online', '>', 0)->where('v2_user.banned', 0)->whereRaw('(v2_user.u+v2_user.d)<v2_user.transfer_enable');
        SubscriptionValidity::whereUnexpired($query, 'v2_user.expired_at');
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode);
        return $query->groupBy('ac.user_id')->selectRaw('ac.user_id, SUM(ac.online) AS total')->pluck('total','user_id')->map(fn ($count) => (int) $count)->all();
    }

    private function openVpnCounts(?string $partnerCode = null): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('speedbox_openvpn_sessions')) return [];
        $query = $this->openVpnSessions();
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode);

        return $query->selectRaw('ov_session.user_id,COUNT(DISTINCT ov_session.identity) AS total')
            ->groupBy('ov_session.user_id')->pluck('total', 'user_id')->map(fn ($count) => (int) $count)->all();
    }

    private function ipsecCounts(?string $partnerCode = null, ?array $ids = null, ?array &$display = null): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('speedbox_ipsec_accounts')) return [];
        $query = DB::table('speedbox_ipsec_accounts as accounts')
            ->join('v2_user', 'v2_user.id', '=', 'accounts.user_id')
            ->join('speedbox_ipsec_instances as instance', 'instance.id', '=', 'accounts.instance_id')
            ->tap(fn ($q) => VpnCountries::scope($q,'v2_user.ipsec_instance_id','instance.id'))
            ->whereIn('v2_user.service_type', \App\Models\IpsecInstance::PROTOCOLS)
            ->where('instance.enabled', true)->whereIn('instance.status', ManagedVpnOnline::IPSEC_STATES);
        if ($ids !== null) $query->whereIn('accounts.user_id', $ids);
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode);
        if ($display === null) $query->where('accounts.online', '>', 0);
        $rows = $query->get(['accounts.user_id','accounts.instance_id','instance.managed_server_id',
            'accounts.uploaded','accounts.downloaded','v2_user.u','v2_user.d','v2_user.reset_count',
            'v2_user.banned','v2_user.expired_at','v2_user.transfer_enable']);
        $keys = $rows->map(fn ($r) => ManagedVpnOnline::ipsecKey($r->instance_id, $r->managed_server_id))->unique()->values()->all();
        $samples = $keys ? \Illuminate\Support\Facades\Cache::many($keys) : [];
        $counts = [];
        foreach ($rows as $row) {
            $id = (int) $row->user_id;
            $sample = $samples[ManagedVpnOnline::ipsecKey($row->instance_id, $row->managed_server_id)] ?? [];
            $count = $sample['online'][$id] ?? 0;
            $billed = (int) $row->u + (int) $row->d;
            if ($count && !$row->banned && $billed < $row->transfer_enable && SubscriptionValidity::unexpired($row->expired_at)) {
                $counts[$id] = ($counts[$id] ?? 0) + $count;
            }
            if ($display !== null) {
                $pending = max(0, ($sample['usage'][$id] ?? 0) - $row->uploaded - $row->downloaded);
                $display[$id] = ['usage_bytes'=>($display[$id]['usage_bytes'] ?? $billed) + $pending, 'usage_reset'=>(int) $row->reset_count];
            }
        }
        return $counts;
    }

    public function openVpnInstanceUserCounts(array $ids): array
    {
        if (!$ids) return [];

        return $this->openVpnSessions()->whereIn('node.instance_id', $ids)
            ->selectRaw('node.instance_id, COUNT(DISTINCT ov_session.user_id) AS total')
            ->groupBy('node.instance_id')->pluck('total', 'instance_id')->map(fn ($count) => (int) $count)->all();
    }

    public function openVpnNodeCounts(array $ids): array
    {
        if (!$ids) return [];
        return $this->openVpnSessions()->whereIn('node.instance_id', $ids)
            ->selectRaw('node.id, COUNT(*) AS total')->groupBy('node.id')
            ->pluck('total', 'id')->map(fn ($count) => (int) $count)->all();
    }

    private function openVpnSessions(): Builder
    {
        $query = DB::table('speedbox_openvpn_sessions as ov_session')
            ->join('speedbox_openvpn_profiles as profile', 'profile.identity', '=', 'ov_session.identity')
            ->join('speedbox_openvpn_nodes as node', 'node.id', '=', 'ov_session.node_id')
            ->join('speedbox_openvpn_instances as instance', 'instance.id', '=', 'node.instance_id')
            ->join('v2_user', 'v2_user.id', '=', 'ov_session.user_id')
            ->where('v2_user.service_type', 'openvpn')->tap(fn ($q) => VpnCountries::scope($q,'v2_user.openvpn_instance_id','node.instance_id'))
            ->whereColumn('profile.instance_id', 'node.instance_id')->whereColumn('profile.user_id', 'ov_session.user_id')
            ->where('node.desired', true)->where('instance.enabled', true)->whereNull('ov_session.closed_at')
            ->where('ov_session.expires_at', '>', time())->where('v2_user.banned', 0)
            ->whereRaw('profile.device <= CASE WHEN v2_user.device_limit > 0 THEN v2_user.device_limit ELSE 1 END')
            ->whereRaw('(v2_user.u+v2_user.d)<v2_user.transfer_enable');
        SubscriptionValidity::whereUnexpired($query, 'v2_user.expired_at');

        return $query;
    }

    public function activeIpTotal(?string $partnerCode = null): int
    {
        return $this->summary($partnerCode)['ips'];
    }

    /** One query for a whole node list. Aliases pass the ID of their runtime node. */
    public function nodeUserCounts(array $nodeIds): array
    {
        $nodeIds = array_values(array_unique(array_filter(array_map('intval', $nodeIds), fn ($id) => $id > 0)));
        if (!$nodeIds) return [];
        return DB::table('speedbox_connection_leases')
            ->whereIn('node_id', $nodeIds)->where('expires_at', '>', time())
            ->whereIn('user_id', DB::table('v2_user')->select('id'))
            ->select('node_id')->selectRaw('COUNT(DISTINCT user_id) AS users_online')
            ->groupBy('node_id')->pluck('users_online', 'node_id')->map(fn ($count) => (int) $count)->all();
    }

    public function counts(array $ids, ?array &$unknown = null, ?array &$lastSeen = null): array
    {
        if (!$ids) return [];
        $counts = [];
        $query = DB::table('speedbox_connection_leases')
            ->whereIn('user_id', $this->v2RayAccounts()->whereIn('id', $ids)->select('id'))
            ->where('expires_at', '>', 0)
            ->select('user_id')->selectRaw('COUNT(DISTINCT CASE WHEN expires_at > ? THEN source_ip END) AS online_count,
                MAX(expires_at) AS expiry', [time()])->groupBy('user_id');
        foreach ($query->get() as $row) {
            if ($row->online_count) $counts[$row->user_id] = (int) $row->online_count;
            if ($lastSeen !== null) $lastSeen[$row->user_id] = min(time(), (int) $row->expiry - ConnectionAdmission::TTL);
        }

        return array_intersect_key($this->managedCounts($ids, null, $unknown), array_flip($ids)) + $counts;
    }

    private function outlineCounts(?array $ids = null, ?string $partnerCode = null): array
    {
        if (!DB::connection()->getSchemaBuilder()->hasTable('speedbox_outline_profiles')) return [];
        $query = DB::table('speedbox_outline_profiles as profile')
            ->join('v2_user', 'v2_user.id', '=', 'profile.user_id')
            ->join('speedbox_outline_instances as instance', 'instance.id', '=', 'profile.instance_id')
            ->where('v2_user.service_type', 'outline')
            ->tap(fn ($q) => VpnCountries::scope($q,'v2_user.outline_instance_id','instance.id'))
            ->where('instance.enabled', true)->whereIn('instance.status', \App\Models\OutlineInstance::DEPLOYED_STATES)
            ->whereNotNull('instance.last_synced_at')
            ->where('profile.last_seen_at', '>', time() - ManagedVpnOnline::OUTLINE_STALE_AFTER)->where('v2_user.banned', 0)
            ->whereRaw('profile.device <= CASE WHEN v2_user.device_limit > 0 THEN v2_user.device_limit ELSE 1 END')
            ->whereRaw('(v2_user.u + v2_user.d) < v2_user.transfer_enable');
        SubscriptionValidity::whereUnexpired($query, 'v2_user.expired_at');

        if ($ids !== null) $query->whereIn('profile.user_id', $ids);
        if ($partnerCode !== null) PanelAccountOwnership::scope($query, $partnerCode);

        return $query->selectRaw('profile.user_id, COUNT(DISTINCT profile.id) AS total')
            ->groupBy('profile.user_id')->pluck('total', 'user_id')->map(fn ($count) => (int) $count)->all();
    }
}
