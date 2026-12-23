<?php

namespace App\Services\Growth;

use App\Services\TelegramNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Amounts are integer toman. All dates use the panel's Tehran timezone.
final class PartnerCampaigns
{
    public const AMOUNTS = [1000000, 3000000, 5000000, 10000000, 20000000];

    public static function title(string $kind): string
    {
        if ($kind === 'league') {
            return 'لیگ نمایندگان';
        }

        return $kind === 'charge' ? 'شارژ هدیه' : 'معرفی نماینده جدید';
    }

    public static function eligible(array $rules, int $user): bool
    {
        return ! $rules['partners'] || in_array($user, $rules['partners'], true);
    }

    public static function remaining(object $c): int
    {
        return $c->budget ? max(0, $c->budget - $c->spent - $c->reserved) : PHP_INT_MAX;
    }

    public static function available(object $c, array $rules, int $user): int
    {
        if ($c->kind !== 'league' && ! self::eligible($rules, $user)) {
            return 0;
        }
        // New campaign terms have no budget or per-partner limits. Historical periods retain their rules.
        if (! isset($rules['cap'], $rules['limit'])) {
            return PHP_INT_MAX;
        }
        $paid = DB::table('partner_campaign_rewards')->where('campaign_id', $c->id)->where('partner_id', $user);
        $entries = DB::table('partner_campaign_entries')->where('campaign_id', $c->id)->where('partner_id', $user);
        if ($rules['limit'] && ($c->kind === 'charge' ? $paid : $entries)->count() >= $rules['limit']) {
            return 0;
        }
        $left = self::remaining($c);
        if ($rules['cap']) {
            $left = min($left, $rules['cap'] - $paid->sum('amount') - $entries->sum('reserved'));
        }

        return max(0, $left);
    }

    public static function rate(array $rules, int $amount, string $method, int $left): int
    {
        if (! in_array($method, $rules['methods'] ?? ['card', 'crypto'], true)) {
            return 0;
        }
        $gift = 0;
        foreach ($rules['steps'] as $step) {
            if ($amount < $step['min']) {
                break;
            }
            $gift = $rules['mode'] === 'fixed' ? $step['value'] : intdiv($amount * $step['value'], 100);
        }

        return min($gift, $left);
    }

    private static function periods(string $kind, $at, bool $lock = false)
    {
        $query = DB::table('partner_campaign_periods')->where('kind', $kind)
            ->where('opens', '<=', $at)->where('closes', '>', $at)->orderBy('campaign_id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    // SQLite ignores FOR UPDATE. Take its write lock before reading the budget
    // to avoid concurrent readers trying to upgrade their locks at the same time.
    private static function serializeSqlite(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::table('partner_campaign_settings')->where('id', 1)->update(['checkpoint' => DB::raw('checkpoint')]);
        }
    }

    // One winner per payment or referral. Lock campaigns in a stable order before reading limits.
    private static function winner(string $kind, int $user, $at, int $amount = 0, string $method = ''): ?array
    {
        self::serializeSqlite();
        $periods = self::periods($kind, $at, true);
        if ($periods->isEmpty()) {
            return null;
        }
        $campaigns = DB::table('partner_campaigns')->whereIn('id', $periods->pluck('campaign_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $winner = null;
        foreach ($periods as $period) {
            $c = $campaigns[$period->campaign_id];
            $rules = json_decode($period->rules, true);
            $left = self::available($c, $rules, $user);
            if (! $left) {
                continue;
            }
            $gift = $kind === 'charge' ? self::rate($rules, $amount, $method, $left) : array_sum(array_column($rules['steps'], 'value'));
            if ($gift > $left || $gift <= ($winner['gift'] ?? 0)) {
                continue;
            }
            $winner = compact('gift', 'rules', 'c');
        }

        return $winner;
    }

    public static function offers(int $user, $at = null, bool $includeLeague = false, bool $details = false): array
    {
        $offers = [];
        if (! Schema::hasTable('partner_campaigns')) {
            return [];
        }
        $at ??= now();
        $rows = DB::table('partner_campaign_periods as p')->join('partner_campaigns as c', 'c.id', '=', 'p.campaign_id')
            ->where('p.opens', '<=', $at)->where('p.closes', '>', $at)
            ->get(['c.id', 'c.budget', 'c.spent', 'c.reserved', 'c.starts_at', 'p.id as period_id', 'p.kind', 'p.closes', 'p.rules']);
        foreach ($rows as $c) {
            $r = json_decode($c->rules, true);
            $left = self::available($c, $r, $user);
            if (! $left) {
                continue;
            }
            if ($c->kind === 'referral' && array_sum(array_column($r['steps'], 'value')) > $left) {
                continue;
            }
            if ($c->kind === 'league') {
                if (! $includeLeague) {
                    continue;
                }
                $r['start'] = $c->starts_at;
                $r['end'] = $c->closes;
                $r['campaign'] = $c->id;
                if (! $details && $r['mode'] === 'growth' && (MonthlyLeague::baseline($r['start'], $r['end'], [$user])[$user] ?? 0) < $r['min']) {
                    continue;
                }
                if ($details) {
                    $row = collect(MonthlyLeague::ranking($r))->firstWhere('id', $user);
                    if (! $row) {
                        continue;
                    }
                    $r['standing'] = array_intersect_key($row, array_flip(['sales', 'previous', 'score', 'rank']));
                }
            }
            unset($r['partners'], $r['notify']);
            $r += ['methods' => ['card', 'crypto'], 'limit' => 0, 'cap' => 0];
            $offers[] = $r + ['id' => $c->id, 'period_id' => (int) $c->period_id, 'title' => self::title($c->kind),
                'kind' => $c->kind, 'ends_at' => $c->closes, 'available' => $left];
        }

        return $offers;
    }

    public static function quote(array $offers, int $amount, string $method): int
    {
        $best = 0;
        foreach ($offers as $r) {
            if ($r['kind'] === 'charge') {
                $best = max($best, self::rate($r, $amount, $method, $r['available']));
            }
        }

        return $best;
    }

    public static function paymentGift(object $order, string $method): int
    {
        try {
            if (! Schema::hasTable('partner_campaigns')) {
                return 0;
            }
            if ($order->status === 'paid') {
                return (int) DB::table('partner_campaign_rewards')->where('event_key', $method.':'.$order->id)->value('amount');
            }
            if (! in_array($order->status, ['pending', 'checking'], true)) {
                return 0;
            }

            return self::quote(self::offers($order->user_id, $order->created_at), $order->amount_irt, $method);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    public static function mine(int $user): array
    {
        $offers = array_map(static function (array $offer) {
            unset($offer['available']);

            return $offer;
        }, self::offers($user, null, true, true));
        $entries = DB::table('partner_campaign_entries as e')->leftJoin('panel_users as u', 'e.referee_id', '=', 'u.id')
            ->where('e.partner_id', $user)->orderByDesc('e.id')->get(['e.*', 'u.code'])->map(function ($e) {
                $steps = json_decode($e->steps, true);
                $done = 0;
                $percent = 100;
                foreach ($steps as $step) {
                    if ($e->volume < $step['min']) {
                        $percent = (int) floor(100 * $e->volume / $step['min']);
                        break;
                    }
                    $done++;
                }

                return ['id' => $e->id, 'code' => $e->code, 'done' => $done, 'steps' => $steps, 'percent' => $percent,
                    'deadline' => $e->deadline, 'closed' => (bool) $e->closed, 'volume' => (int) $e->volume];
            });
        $rewards = DB::table('partner_campaign_rewards')->where('partner_id', $user)->orderByDesc('id')
            ->get(['id', 'campaign_id', 'method', 'amount', 'created_at', 'transaction_id', 'source_id']);

        return compact('offers', 'entries', 'rewards');
    }

    public static function awardLeague(object $campaign, object $partner, array $row, int $admin): void
    {
        self::pay($campaign, $partner, 'league:'.$campaign->id.':'.$partner->id, 'league', $row['rank'], 0, $row['prize'], $admin);
    }

    // Called only with campaign and beneficiary locked, in the same transaction as its business event.
    private static function pay(object $campaign, object $partner, string $key, string $method, int $source, int $principal, int $amount, ?int $admin = null): void
    {
        $after = (int) $partner->credit + $amount;
        $tx = DB::table('panel_transactions')->insertGetId([
            'panel_user_id' => $partner->id, 'type' => $admin ? 'league_prize' : 'campaign_reward', 'direction' => 'credit', 'status' => 'success',
            'amount' => $amount, 'balance_before' => (int) $partner->credit, 'balance_after' => $after, 'quantity' => 1, 'currency' => 'IRT',
            'performed_by_role' => $admin ? 'admin' : 'system', 'performed_by_id' => $admin,
            'reference_type' => 'partner_campaign', 'reference_id' => $campaign->id, 'idempotency_key' => 'partner_reward:'.$key,
            'meta' => json_encode(['title' => self::title($campaign->kind), 'event' => $key, 'method' => $method], JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('partner_campaign_rewards')->insert([
            'campaign_id' => $campaign->id, 'partner_id' => $partner->id, 'event_key' => $key, 'method' => $method,
            'source_id' => $source, 'principal' => $principal, 'amount' => $amount, 'transaction_id' => $tx, 'created_at' => now(),
        ]);
        DB::table('panel_users')->where('id', $partner->id)->update(['credit' => $after, 'updated_at' => now()]);
        $partner->credit = $after;
        $changes = ['spent' => $campaign->spent + $amount];
        if ($method === 'referral') {
            $changes['reserved'] = $campaign->reserved - $amount;
        }
        DB::table('partner_campaigns')->where('id', $campaign->id)->update($changes);
        foreach ($changes as $k => $v) {
            $campaign->$k = $v;
        }
    }

    // A failed award must never roll back or invalidate an already confirmed wallet deposit.
    public static function afterPayment(int $id): void
    {
        DB::afterCommit(static function () use ($id) {
            try {
                if (Schema::hasTable('partner_campaigns')) {
                    self::settle($id);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    public static function settle(int $id): void
    {
        $tx = DB::table('panel_transactions')->where('status', 'success')->where('direction', 'credit')->find($id);
        if (! $tx || $tx->amount <= 0 || $tx->amount > PHP_INT_MAX / 100 || ! in_array($tx->type, ['wallet_topup_card', 'wallet_topup_crypto'], true)) {
            return;
        }
        $user = (int) $tx->panel_user_id;
        $source = (int) $tx->reference_id;
        $method = 'card';
        $type = $tx->reference_type;
        if (in_array($type, ['panel_wallet_receipt', 'panel_wallet_receipts'], true)) {
            $receipt = DB::table('panel_wallet_receipts')->where('user_id', $user)->where('status', 'verified')->where('method', 'card')->find($source);
            if (! $receipt || $receipt->path === 'manual://admin' || (int) $receipt->amount !== (int) $tx->amount) {
                return;
            }
            if ($receipt->card_topup_id) {
                $type = 'panel_wallet_card_topup';
                $source = (int) $receipt->card_topup_id;
            } else {
                $at = $receipt->created_at;
                $key = 'receipt:'.$source;
            }
        }
        if ($type === 'panel_wallet_card_topup' || $type === 'panel_crypto_topup') {
            $method = $type === 'panel_crypto_topup' ? 'crypto' : 'card';
            $order = DB::table($type.'s')->where('user_id', $user)->where('status', 'paid')->find($source);
            if (! $order || (int) $order->amount_irt !== (int) $tx->amount) {
                return;
            }
            $at = $order->created_at;
            $key = $method.':'.$source;
        }
        if (isset($key) && DB::table('partner_campaign_rewards')->where('event_key', $key)->exists()) {
            return;
        }
        if (empty($at) || $tx->type !== 'wallet_topup_'.$method) {
            return;
        }
        DB::transaction(function () use ($user, $method, $tx, $at, $key) {
            $best = self::winner('charge', $user, $at, (int) $tx->amount, $method);
            if (! $best) {
                return;
            }
            $partner = DB::table('panel_users')->where('role', 2)->where('banned', 0)->lockForUpdate()->find($user);
            if (! $partner || DB::table('partner_campaign_rewards')->where('event_key', $key)->lockForUpdate()->first()) {
                return;
            }
            self::pay($best['c'], $partner, $key, $method, $tx->id, (int) $tx->amount, $best['gift']);
        }, 3);
    }

    // Reserve the full schedule up front so later budget use cannot invalidate an accepted referral.
    public static function enroll(int $id): void
    {
        $ref = DB::table('panel_referrals')->where('status', 'approved')->find($id);
        if (! $ref || ! $ref->decided_at || ! $ref->referee_id || ! $ref->referrer_id || $ref->referrer_id == $ref->referee_id) {
            return;
        }
        if (DB::table('partner_campaign_entries')->where('referee_id', $ref->referee_id)->exists()) {
            return;
        }
        DB::transaction(function () use ($ref) {
            $best = self::winner('referral', (int) $ref->referrer_id, $ref->decided_at);
            if (! $best) {
                return;
            }
            $partner = DB::table('panel_users')->where('role', 2)->where('banned', 0)->lockForUpdate()->find($ref->referrer_id);
            if (! $partner || DB::table('partner_campaign_entries')->where('referee_id', $ref->referee_id)->lockForUpdate()->first()) {
                return;
            }
            DB::table('partner_campaign_entries')->insert([
                'campaign_id' => $best['c']->id, 'partner_id' => $partner->id, 'referee_id' => $ref->referee_id,
                'referral_id' => $ref->id, 'joined_at' => $ref->decided_at,
                'deadline' => Carbon::parse($ref->decided_at)->addDays($best['rules']['days']),
                'steps' => json_encode($best['rules']['steps']), 'reserved' => $best['gift'],
            ]);
            DB::table('partner_campaigns')->where('id', $best['c']->id)->increment('reserved', $best['gift']);
        }, 3);
    }

    public static function sales()
    {
        return DB::table('panel_transactions as t')->leftJoin('speedbox_subscription_reservations as r', 'r.transaction_id', '=', 't.id')
            ->where('t.direction', 'debit')->where('t.status', 'success')->where('t.amount', '>', 0)
            ->whereIn('t.type', ['account_purchase', 'account_extend'])
            ->where(fn ($q) => $q->whereNull('t.plan_key_after')->orWhere('t.plan_key_after', '!=', 'test'))
            ->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.state', 'activated'));
    }

    public static function progress(int $id): void
    {
        DB::transaction(function () use ($id) {
            self::serializeSqlite();
            $e = DB::table('partner_campaign_entries')->where('closed', false)->lockForUpdate()->find($id);
            if (! $e) {
                return;
            }
            $volume = (int) self::sales()->where('t.panel_user_id', $e->referee_id)->where('t.created_at', '>=', $e->joined_at)
                ->where('t.created_at', '<', $e->deadline)->where(fn ($q) => $q->whereNull('r.id')->orWhere('r.activated_at', '<', $e->deadline))->sum('t.amount');
            $due = $e->deadline <= now()->toDateTimeString();
            if (! $due && $volume === $e->volume) {
                return;
            }
            $c = DB::table('partner_campaigns')->lockForUpdate()->find($e->campaign_id);
            $partner = DB::table('panel_users')->where('role', 2)->where('banned', 0)->lockForUpdate()->find($e->partner_id);
            if ($partner) {
                foreach (json_decode($e->steps, true) as $index => $step) {
                    if ($volume < $step['min']) {
                        break;
                    }
                    $key = "referral:{$id}:{$index}";
                    if (DB::table('partner_campaign_rewards')->where('event_key', $key)->exists()) {
                        continue;
                    }
                    self::pay($c, $partner, $key, 'referral', $id, $step['min'], $step['value']);
                    $e->reserved -= $step['value'];
                }
            } elseif (! $due) {
                return;
            }
            if ($due && $e->reserved) {
                DB::table('partner_campaigns')->where('id', $c->id)->decrement('reserved', $e->reserved);
                $e->reserved = 0;
            }
            DB::table('partner_campaign_entries')->where('id', $id)->update(['volume' => $volume, 'reserved' => $e->reserved, 'closed' => ! $e->reserved]);
        }, 3);
    }

    public static function reconcile(): void
    {
        if (! Schema::hasTable('partner_campaign_settings')) {
            return;
        }
        $settings = DB::table('partner_campaign_settings')->find(1);
        $until = now();
        if (! DB::table('partner_campaign_periods')->exists()) {
            DB::table('partner_campaign_settings')->where('id', 1)->update(['checkpoint' => $until]);

            return;
        }
        $start = Carbon::parse($settings->checkpoint)->subMinutes(5);
        DB::table('panel_transactions')->whereIn('type', ['wallet_topup_card', 'wallet_topup_crypto'])->where('status', 'success')
            ->whereBetween('updated_at', [$start, $until])->select('id')->chunkById(100, fn ($rows) => $rows->each(fn ($row) => self::settle($row->id)));
        DB::table('panel_referrals')->where('status', 'approved')->whereBetween('decided_at', [$start, $until])
            ->select('id')->chunkById(100, fn ($rows) => $rows->each(fn ($row) => self::enroll($row->id)));
        DB::table('partner_campaign_settings')->where('id', 1)->update(['checkpoint' => $until]);
        DB::table('partner_campaign_entries')->where('closed', false)->select('id')->chunkById(100, fn ($rows) => $rows->each(fn ($row) => self::progress($row->id)));
        $pending = DB::table('partner_campaign_rewards')->whereNull('notified_at');
        foreach ($pending->orderBy('id')->limit(30)->get() as $row) {
            $chat = DB::table('panel_users')->where('id', $row->partner_id)->where('banned', 0)->value('telegram_user_id');
            try {
                if ($chat && \App\Services\TelegramConfig::enabled()) {
                    app(TelegramNotifier::class)->sendTextTo((string) $chat, PartnerCampaignBot::rewardNotice($row->method, $row->amount, $row->source_id));
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Partner campaign notification failed', ['reward' => $row->id]);

                continue;
            }
            DB::table('partner_campaign_rewards')->where('id', $row->id)->update(['notified_at' => now()]);
        }
    }
}
