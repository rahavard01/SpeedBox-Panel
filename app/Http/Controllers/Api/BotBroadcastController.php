<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserBotSetting;
use App\Services\TelegramConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\TelegramBroadcast\{BroadcastQueue, BroadcastReport};

class BotBroadcastController extends Controller
{
    public function userBot(Request $request)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $setting = $this->userSetting($request);

        if (!$setting || empty($setting->bot_token)) {
            return response()->json([
                'status' => 'error',
                'message' => 'توکن ربات کاربران تنظیم نشده است',
            ], 422);
        }

        $campaign = app(BroadcastQueue::class)->panel((string) $setting->bot_token, 'users',
            (int) $setting->id, $data['message'], (string) $setting->owner_telegram_chat_id,
            $request->header('Idempotency-Key'));

        return $this->queued($campaign, false);
    }

    public function partnersBot(Request $request)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $token = TelegramConfig::token();

        if (!$token) {
            return response()->json([
                'status' => 'error',
                'message' => 'توکن ربات نمایندگان تنظیم نشده است',
            ], 422);
        }

        $panelUserId = (int) $this->resolveOwner($request)['id'];

        $campaign = app(BroadcastQueue::class)->panel($token, 'partners_panel', $panelUserId,
            $data['message'], '', $request->header('Idempotency-Key'));

        return $this->queued($campaign, true);
    }

    public function userStatus(Request $request, BroadcastReport $report)
    {
        $setting = $this->userSetting($request);
        return response()->json($report->latest($setting?->bot_token, $setting?->id, false))
            ->header('Cache-Control', 'private, no-store');
    }

    public function partnersStatus(BroadcastReport $report)
    {
        return response()->json($report->latest(TelegramConfig::token(), null, true))
            ->header('Cache-Control', 'private, no-store');
    }

    private function userSetting(Request $request): ?UserBotSetting
    {
        $owner = $this->resolveOwner($request);

        return UserBotSetting::where('owner_type', $owner['type'])
            ->where('owner_id', $owner['id'])->first();
    }

    private function queued(?int $campaign, bool $partners)
    {
        if ($campaign === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'ارسال گروهی دیگری در حال انجام است. پس از پایان آن دوباره تلاش کنید.',
            ], 409);
        }
        return response()->json([
            'status' => 'success',
            'state' => 'queued',
            'broadcast_id' => $campaign,
            'message' => BroadcastReport::progress($partners),
        ], 202);
    }

    private function resolveOwner(Request $request): array
    {
        $user = $request->user();

        $panelUser = DB::table('panel_users')
            ->whereRaw('LOWER(email) = ?', [strtolower((string) $user->email)])
            ->first();

        abort_unless($panelUser, 403);

        return [
            'type' => ((int) ($panelUser->role ?? 0) === 1) ? 'admin' : 'partner',
            'id' => (int) $panelUser->id,
        ];
    }
}
