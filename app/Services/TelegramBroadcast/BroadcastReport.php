<?php

namespace App\Services\TelegramBroadcast;

use App\Support\JalaliDateFormatter;
use Illuminate\Support\Facades\DB;

final class BroadcastReport
{
    public static function progress(bool $partners): string
    {
        $audience = $partners ? 'نمایندگان' : 'کاربران ربات';
        return "📣 ارسال پیام گروهی به {$audience} در حال انجام است.\nنتیجه پس از پایان ارسال به شما اطلاع داده می‌شود.";
    }

    public static function counts(int $id): array
    {
        $states = DB::table(BroadcastQueue::RECIPIENTS)->where('broadcast_id', $id)
            ->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');

        return [
            'total' => (int) array_sum($states->all()),
            'sent' => (int) ($states['sent'] ?? 0),
            'failed' => (int) ($states['failed'] ?? 0) + (int) ($states['blocked'] ?? 0),
            'uncertain' => (int) ($states['uncertain'] ?? 0),
        ];
    }

    public static function summary(array $counts): string
    {
        $digits = fn (int $number) => JalaliDateFormatter::persianDigits((string) $number);
        return "📣 ارسال پیام گروهی به پایان رسید.\n\n"
            ."👥 کل گیرندگان: ".$digits($counts['total'])." نفر\n"
            ."✅ ارسال موفق: ".$digits($counts['sent'])." نفر\n"
            ."❌ ارسال ناموفق: ".$digits($counts['failed'])." نفر\n"
            ."⚠️ نتیجه نامشخص: ".$digits($counts['uncertain'])." نفر";
    }

    public function latest(?string $token, ?int $settingId, bool $partners): array
    {
        if (!$token || (!$partners && !$settingId)) {
            return ['busy' => false, 'campaign' => null];
        }

        $bot = DB::table(BroadcastQueue::CAMPAIGNS)->where('bot_key', hash('sha256', $token));
        $scope = $partners
            ? (clone $bot)->whereIn('audience', ['partners_panel', 'partners_webhook'])
            : (clone $bot)->where('audience', 'users')->where('scope_id', $settingId);

        // Ignore receipts of rejected submissions. Keep the last actual
        // campaign even after detailed recipient records have been pruned.
        $campaign = $scope->where(fn ($q) => $q->whereNull('finished_at')
            ->orWhere('prepared', true)->orWhereNotNull('result_counts'))
            ->latest('id')->first(['id', 'created_at', 'finished_at', 'prepared', 'result_counts']);

        $busy = (clone $bot)->whereNull('finished_at')->exists();
        if (!$campaign) {
            return ['busy' => $busy, 'campaign' => null];
        }

        $counts = $campaign->result_counts !== null ? json_decode($campaign->result_counts, true, flags: JSON_THROW_ON_ERROR)
            : ($campaign->finished_at && $campaign->prepared ? self::counts((int) $campaign->id) : null);

        return ['busy' => $busy, 'campaign' => [
            'id' => (int) $campaign->id,
            'created_at' => JalaliDateFormatter::forTelegram((int) $campaign->created_at, 'H:i Y/m/d'),
            'finished_at' => $campaign->finished_at ? JalaliDateFormatter::forTelegram((int) $campaign->finished_at, 'H:i Y/m/d') : null,
            'counts' => $counts,
            'message' => $counts !== null ? self::summary($counts) : ($campaign->finished_at ? null : self::progress($partners)),
        ]];
    }
}
