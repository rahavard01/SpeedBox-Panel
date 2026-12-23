<?php

namespace App\Http\Controllers\Api;

use App\Services\SubscriptionConnectionGuides;
use App\Services\SubscriptionTheme;
use App\Support\JalaliDateFormatter;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SubscriptionThemeController
{
    public function show(Request $request)
    {
        return response()->json([
            'theme' => SubscriptionTheme::resolve($request->user()->subscription_theme),
            'options' => SubscriptionTheme::OPTIONS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request)
    {
        $theme = $request->validate([
            'theme' => ['required', 'string', Rule::in(array_keys(SubscriptionTheme::OPTIONS))],
        ])['theme'];

        DB::table('panel_users')->where('id', $request->user()->getAuthIdentifier())
            ->update(['subscription_theme' => $theme === 'classic' ? null : $theme]);

        return response()->json(['theme' => $theme]);
    }

    public function preview(string $theme)
    {
        abort_unless(isset(SubscriptionTheme::OPTIONS[$theme]), 404);
        $url = 'https://sub.example/s/Ab6K94dNz31TFy8L';
        $writer = new Writer(new ImageRenderer(new RendererStyle(256), new SvgImageBackEnd()));
        $guides = [];
        foreach (['ios' => 'Shadowrocket', 'android' => 'SPEEDBOX', 'windows' => 'SPEEDBOX', 'macos' => 'V2Box'] as $platform => $name) {
            $guides[$platform] = [
                'title' => 'راهنمای اتصال '.SubscriptionConnectionGuides::PLATFORMS[$platform],
                'platform_label' => SubscriptionConnectionGuides::PLATFORMS[$platform],
                'card_app' => $name, 'app' => $name, 'download_url' => '',
                'steps' => [['text' => 'لینک اشتراک را کپی کنید.'], ['text' => 'در برنامه، گزینهٔ افزودن اشتراک را انتخاب کنید.']],
                'notes' => [], 'notes_title' => '',
            ];
        }

        return response()->view('client.subscribe', [
            'theme' => $theme, 'preview' => true, 'service_type' => 'v2ray',
            'username' => 'Aria-2048', 'status' => 'active', 'telegram_bot_url' => '#',
            'data_limit' => '100 GB', 'data_used' => '36 GB', 'data_remaining' => '64 GB',
            'usage_percent' => 36, 'remaining_days' => 24,
            'expired_date' => JalaliDateFormatter::format(now()->addDays(24)->timestamp, 'Y/m/d'),
            'online_count' => 1, 'device_limit' => 3, 'connection_guides' => $guides,
            'subscription_url' => $url, 'qr_code' => base64_encode($writer->writeString($url)),
        ])->header('Cache-Control', 'private, no-store');
    }
}
