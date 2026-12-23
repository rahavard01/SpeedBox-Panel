<?php

namespace App\Services\Growth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MonthlyLeague
{
    private static function sales($from, $to, array $partners, ?int $campaign = null)
    {
        $at = DB::raw('COALESCE(r.activated_at,t.created_at)');

        return PartnerCampaigns::sales()
            ->when($partners, fn ($q) => $q->whereIn('t.panel_user_id', $partners))
            ->where($at, '>=', $from)->where($at, '<', $to)
            ->where(fn ($q) => $q->whereNull('t.meta->refunded')->orWhere('t.meta->refunded', false))
            ->when($campaign, fn ($q) => $q->whereExists(fn ($p) => $p->selectRaw('1')
                ->from('partner_campaign_periods as p')->where('p.campaign_id', $campaign)
                ->whereColumn('p.opens', '<=', $at)->whereColumn('p.closes', '>', $at)))
            ->groupBy('t.panel_user_id')->selectRaw('t.panel_user_id, sum(t.amount) as volume')
            ->pluck('volume', 'panel_user_id');
    }

    public static function baseline($start, $end, array $ids)
    {
        $start = Carbon::parse($start);

        return self::sales($start->copy()->subSeconds(Carbon::parse($end)->timestamp - $start->timestamp), $start, $ids);
    }

    public static function ranking(array $r): array
    {
        $r['partners'] = []; // All eligible partners, including leagues created with a selection.
        $start = Carbon::parse($r['start']);
        if (now()->lt($start)) {
            return [];
        }
        $end = Carbon::parse($r['end']);
        $growth = $r['mode'] === 'growth';
        $base = $growth ? self::baseline($start, $end, $r['partners']) : [];
        $current = self::sales($start, $end->min(now()->addSecond()), $r['partners'], $r['campaign'] ?? null);
        $out = [];
        foreach (DB::table('panel_users')->where('role', 2)->where('banned', 0)
            ->when($r['partners'], fn ($q) => $q->whereIn('id', $r['partners']))->get(['id', 'code']) as $u) {
            $previous = (int) ($base[$u->id] ?? 0);
            if ($growth && $previous < max(1, $r['min'])) {
                continue;
            }
            $sales = (int) ($current[$u->id] ?? 0);
            $score = $growth ? 100 * ($sales - $previous) / $previous : $sales;
            $out[] = ['id' => $u->id, 'code' => $u->code, 'sales' => $sales, 'previous' => $previous, 'score' => $score];
        }
        usort($out, fn ($a, $b) => ($b['score'] <=> $a['score']) ?: ($b['sales'] <=> $a['sales']) ?: ($a['id'] <=> $b['id']));
        foreach ($out as $i => &$row) {
            $row['rank'] = $i + 1;
            $row['prize'] = $row['score'] > 0 ? ($r['prizes'][$i] ?? 0) : 0;
            $row['score'] = round($row['score'], 2);
        }

        return $out;
    }

    public static function report(object $c): array
    {
        $paid = DB::table('partner_league_results')->where('campaign_id', $c->id)->first();
        $rules = json_decode($c->rules, true);
        $rows = $paid ? json_decode($paid->standings, true) : self::ranking($rules + ['campaign' => $c->id, 'start' => $c->starts_at, 'end' => $c->ends_at]);

        return ['standings' => $rows, 'paid_at' => $paid?->paid_at, 'sales' => array_sum(array_column($rows, 'sales')),
            'participants' => count(array_filter($rows, fn ($r) => $r['sales'] > 0)),
            'total' => array_sum($rules['prizes']), 'payable' => array_sum(array_column($rows, 'prize')),
            'digest' => hash('sha256', json_encode([$c->revision, $rows], JSON_THROW_ON_ERROR))];
    }

    public static function settle(int $id, int $admin, string $digest): array
    {
        return DB::transaction(function () use ($id, $admin, $digest) {
            $c = DB::table('partner_campaigns')->whereNull('deleted_at')->where('kind', 'league')->lockForUpdate()->find($id);
            abort_unless($c, 404);
            abort_if(now()->lt($c->ends_at), 422, 'لیگ هنوز به پایان نرسیده است.');
            $result = self::report($c);
            abort_if($result['paid_at'], 409, 'نتایج قبلاً تأیید شده است.');
            abort_unless(hash_equals($result['digest'], $digest), 409, 'نتایج تغییر کرده است. گزارش را دوباره باز کنید.');
            $rows = $result['standings'];
            DB::table('partner_league_results')->insert(['campaign_id' => $id, 'admin_id' => $admin, 'paid_at' => now(),
                'standings' => json_encode($rows, JSON_THROW_ON_ERROR)]);
            foreach ($rows as $row) {
                if (! $row['prize']) {
                    continue;
                }
                $partner = DB::table('panel_users')->where('role', 2)->where('banned', 0)->lockForUpdate()->find($row['id']);
                abort_unless($partner,409,'وضعیت نماینده تغییر کرده است.');
                PartnerCampaigns::awardLeague($c,$partner,$row,$admin);
            }

            return ['ok' => true];
        }, 3);
    }
}
