<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Growth\MonthlyLeague;
use App\Services\Growth\PartnerCampaigns as Campaign;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PartnerCampaignController extends Controller
{
    public function mine(Request $request)
    {
        abort_unless((int) $request->user()->role === 2, 403);
        $id = (int) $request->user()->id;
        if ($request->boolean('quotes')) {
            $offers = Campaign::offers($id);
            $quotes = [];
            foreach (['card', 'crypto'] as $method) {
                foreach (Campaign::AMOUNTS as $amount) {
                    $quotes[$method][$amount] = Campaign::quote($offers, $amount, $method);
                }
            }

            return $quotes;
        }
        if ($request->boolean('menu')) {
            $offers = Campaign::offers($id, null, true);
            $seen = DB::table('partner_campaign_views')->where('partner_id', $id)->whereIn('campaign_id', array_column($offers, 'id'))->pluck('campaign_id')->all();

            return [
                'active' => (bool) $offers,
                'unread' => array_values(array_diff(array_column($offers, 'id'), $seen)),
                'history' => DB::table('partner_campaign_rewards')->where('partner_id', $id)->exists()
                    || DB::table('partner_campaign_entries')->where('partner_id', $id)->exists(),
                'partner_id' => $id,
                'offer_period_ids' => array_column($offers, 'period_id'),
            ];
        }

        return Campaign::mine($id) + ['partner_id' => $id];
    }

    public function seen(Request $r)
    {
        abort_unless((int) $r->user()->role === 2, 403);
        $user = (int) $r->user()->id;
        $ids = $r->validate(['ids' => 'required|array', 'ids.*' => 'integer|min:1'])['ids'];
        $rows = [];
        foreach (Campaign::offers($user, null, true) as $offer) {
            if (in_array($offer['id'], $ids)) {
                $rows[] = ['partner_id' => $user, 'campaign_id' => $offer['id'], 'seen_at' => now()];
            }
        }
        if ($rows) {
            DB::table('partner_campaign_views')->insertOrIgnore($rows);
        }

        return ['seen' => array_column($rows, 'campaign_id')];
    }

    public function pay(Request $r, int $id)
    {
        abort_unless((int) $r->user()->role === 1, 403);

        return MonthlyLeague::settle($id, $r->user()->id, (string) $r->input('digest'));
    }

    public function index()
    {
        $topups = DB::table('partner_campaign_rewards')->whereIn('method', ['card', 'crypto'])
            ->selectRaw('campaign_id, sum(principal) as total')->groupBy('campaign_id')->pluck('total', 'campaign_id');
        $entries = DB::table('partner_campaign_entries')->selectRaw('campaign_id,count(*) as total')->groupBy('campaign_id')->pluck('total', 'campaign_id');
        $now = now()->toDateTimeString();
        $items = DB::table('partner_campaigns')->whereNull('deleted_at')->orderByDesc('id')->get()->map(function ($c) use ($topups, $entries, $now) {
            $c->title = Campaign::title($c->kind);
            $c->rules = json_decode($c->rules, true);
            unset($c->rules['notify']);
            $c->status = match (true) {
                $c->ends_at <= $now => 'پایان یافته',
                ! $c->active => 'متوقف',
                $c->starts_at > $now => 'زمان‌بندی شده',
                default => 'در حال برگزاری'
            };
            $c->topup_total = (int) ($topups[$c->id] ?? 0);
            $c->referral_count = (int) ($entries[$c->id] ?? 0);
            $c->ended = $c->ends_at <= $now;
            $c->locked = $c->ended || ($c->kind === 'league' && $c->starts_at <= $now && DB::table('partner_campaign_periods')->where('campaign_id', $c->id)->where('opens', '<=', $now)->whereColumn('opens', '<', 'closes')->exists());
            $c->own = true;
            $c->can_remove = $this->canRemove($c, $now);

            return $c;
        });

        return ['items' => $items, 'amounts' => Campaign::AMOUNTS];
    }

    private function canRemove(object $campaign, string $now): bool
    {
        if ($campaign->kind === 'league' && DB::table('partner_campaign_periods')->where('campaign_id', $campaign->id)->where('opens', '<=', $now)->whereColumn('opens', '<', 'closes')->exists()) {
            return false;
        }

        return ! $campaign->active || $campaign->ends_at <= $now;
    }

    private function rules(Request $r): array
    {
        if ($r->kind === 'league') {
            $v = $r->validate(['id' => 'nullable|integer|min:1', 'revision' => 'nullable|integer|min:1',
                'starts_at' => 'required|date_format:Y-m-d H:i', 'ends_at' => 'required|date_format:Y-m-d H:i|after:starts_at|after:now',
                'mode' => 'required|in:total,growth', 'min' => 'required_if:mode,growth|integer|min:1|max:1000000000000',
                'prizes' => 'required|array|list|min:1|max:10', 'prizes.*' => 'required|integer|min:1|max:1000000000000']);

            return ['mode' => $v['mode'], 'min' => $v['mode'] === 'growth' ? (int) $v['min'] : 0, 'partners' => [], 'prizes' => array_map('intval', $v['prizes'])];
        }
        $ref = $r->kind === 'referral';
        $tier = ! $ref && $r->mode === 'tier';
        $data = $r->validate([
            'kind' => 'required|in:charge,referral', 'id' => 'nullable|integer|min:1', 'revision' => 'nullable|integer|min:1',
            'starts_at' => 'required|date_format:Y-m-d H:i', 'ends_at' => 'required|date_format:Y-m-d H:i|after:starts_at|after:now',
            'days' => 'required_if:kind,referral|integer|min:1|max:730',
            'mode' => 'required_if:kind,charge|in:percent,tier',
            'steps' => 'required|array|min:1|max:30', 'steps.*.min' => 'required|integer|min:1|max:1000000000000',
            'steps.*.value' => 'required|integer|min:'.($tier ? '0' : '1').'|max:'.($ref ? '1000000000000' : '100'),
        ], ['ends_at.after' => 'پایان رویداد باید بعد از شروع و زمان فعلی باشد.', 'steps.*.value.max' => 'مقدار پاداش از حد مجاز بیشتر است.']);
        $steps = [];
        $last = 0;
        foreach ($data['steps'] as $s) {
            $min = (int) $s['min'];
            abort_if($min <= $last, 422, 'مبلغ مراحل را به ترتیب افزایشی وارد کنید.');
            if (! $ref) {
                abort_if($min > max(Campaign::AMOUNTS), 422, 'حداقل مبلغ از بیشترین شارژ موجود بیشتر است.');
            }
            $steps[] = ['min' => $min, 'value' => (int) $s['value']];
            $last = $min;
        }
        $rules = ['partners' => [], 'steps' => $steps];
        if ($ref) {
            $rules['days'] = (int) $data['days'];
        } else {
            if ($tier) {
                abort_unless(array_column($steps, 'min') === Campaign::AMOUNTS, 422, 'برای همه مبالغ شارژ کیف پول، درصد را مشخص کنید.');
                abort_unless(array_sum(array_column($steps, 'value')) > 0, 422, 'حداقل یک پله باید درصد هدیه داشته باشد.');
            } else {
                abort_unless(count($steps) === 1, 422, 'برای درصد ثابت یک ردیف وارد کنید.');
            }
            $rules['mode'] = $data['mode'];
        }

        return $rules;
    }

    public function save(Request $r, ?int $id = null)
    {
        $edit = $r->isMethod('post');
        $rules = $edit ? $this->rules($r) : null;
        $id = $edit ? $r->input('id') : $id;

        return DB::transaction(function () use ($r, $edit, $id, $rules) {
            $now = now()->toDateTimeString();
            $c = null;
            if ($id) {
                $c = DB::table('partner_campaigns')->whereNull('deleted_at')->lockForUpdate()->find($id);
                abort_unless($c, 404);
                abort_if($c->revision != (int) $r->revision, 409, 'اطلاعات تغییر کرده است. صفحه را تازه کنید.');
                if ($edit && $c->kind === 'league') {
                    abort_if(DB::table('partner_campaign_periods')->where('campaign_id', $id)->where('opens', '<=', $now)->whereColumn('opens', '<', 'closes')->exists(), 409, 'شرایط لیگ بعد از شروع قابل تغییر نیست.');
                }
                DB::table('partner_campaign_periods')->where('campaign_id', $id)->where('closes', '>', $now)->update(['closes' => $now]);
                if ($r->isMethod('delete')) {
                    abort_unless($this->canRemove($c, $now), 409, 'برای حذف رویداد، ابتدا آن را متوقف کنید');
                    DB::table('partner_campaigns')->where('id', $id)->update([
                        'active' => false, 'deleted_at' => $now, 'updated_at' => $now, 'revision' => $c->revision + 1,
                    ]);

                    return ['ok' => true];
                }
                abort_if($c->ends_at <= $now, 422, 'رویداد به پایان رسیده است.');
            }
            $fields = ['updated_at' => $now, 'revision' => ($c->revision ?? 0) + 1];
            if ($edit) {
                abort_if($c && $c->kind !== $r->kind, 422, 'نوع رویداد پس از ایجاد قابل تغییر نیست.');
                $fields += ['kind' => $r->kind, 'rules' => json_encode($rules), 'budget' => $c->budget ?? 0,
                    'starts_at' => $r->starts_at.':00', 'ends_at' => $r->ends_at.':00', 'active' => false];
            } else {
                abort_unless($c, 404);
                $fields['active'] = ! $c->active;
            }
            if ($c) {
                DB::table('partner_campaigns')->where('id', $id)->update($fields);
            } else {
                $id = DB::table('partner_campaigns')->insertGetId($fields + ['created_at' => $now]);
            }
            $c = DB::table('partner_campaigns')->find($id);
            if ($c->active) {
                DB::table('partner_campaign_periods')->insert(['campaign_id' => $id, 'kind' => $c->kind, 'rules' => $c->rules,
                    'opens' => max($now, $c->starts_at), 'closes' => $c->ends_at]);
            }

            return ['ok' => true, 'id' => $id];
        }, 3);
    }

    public function report(Request $r)
    {
        $r->validate([
            'campaign' => 'nullable|integer|min:1',
            'kind' => 'nullable|in:charge,referral,league',
            'start' => 'nullable|date_format:Y-m-d',
            'end' => 'nullable|date_format:Y-m-d|after_or_equal:start',
        ]);
        $range = [
            $r->start ? Carbon::parse($r->start)->startOfDay() : '1970-01-01',
            $r->end ? Carbon::parse($r->end)->endOfDay() : now(),
        ];
        $id = $r->integer('campaign');
        $kind = $r->input('kind');
        if ($id) {
            $campaign = DB::table('partner_campaigns')->find($id);
            abort_unless($campaign, 404);
            $kind = $campaign->kind;
            if ($kind === 'league') {
                return MonthlyLeague::report($campaign);
            }
        }
        $rewards = DB::table('partner_campaign_rewards')
            ->when($id, fn ($q) => $q->where('campaign_id', $id))
            ->whereBetween('created_at', $range);
        $charges = (clone $rewards)->whereIn('method', ['card', 'crypto']);
        $referrals = DB::table('partner_campaign_entries')
            ->when($id, fn ($q) => $q->where('campaign_id', $id))
            ->whereBetween('joined_at', $range);
        $summary = [];
        if (! $kind || $kind === 'charge') {
            $summary += ['charges' => $charges->count(), 'topups' => (int) $charges->sum('principal'), 'charge_reward' => (int) $charges->sum('amount')];
        }
        if (! $kind || $kind === 'referral') {
            $summary += ['invites' => $referrals->count(), 'active' => (clone $referrals)->where('volume', '>', 0)->count(),
                'referral_reward' => (int) (clone $rewards)->where('method', 'referral')->sum('amount')];
        }
        if (! $kind || $kind === 'league') {
            $summary['league_reward'] = (int) (clone $rewards)->where('method', 'league')->sum('amount');
        }
        $summary['spent'] = ($summary['league_reward'] ?? 0) + ($summary['charge_reward'] ?? 0) + ($summary['referral_reward'] ?? 0);

        return compact('summary');
    }
}
