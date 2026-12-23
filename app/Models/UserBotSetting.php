<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserBotSetting extends Model
{
    private const WEBHOOK_READY = 'webhook_ready';
    private const ACTIVATED = 'activated';

    protected $fillable = [
        'owner_type',
        'owner_id',
        'bot_token',
        'bot_username',
        'webhook_secret',
        'owner_telegram_chat_id',
        'owner_connect_code',
        'active_users_only',
        'is_enabled',
        'activation_state',
        'card_payment_enabled',
        'card_ai_auto_approve_enabled',
        'card_sms_auto_approve_enabled',
        'card_sms_shortcut_url',
        'card_sms_android_app_url',
        'crypto_payment_enabled',
        'crypto_asset',
        'crypto_network',
        'crypto_wallet_address',
        'crypto_trongrid_api_key',
        'crypto_bscscan_api_key',
        'card_number',
        'card_holder',
        'card_description',
        'support_username',
        'force_channel_join_enabled',
        'force_channel_join_chat',
        'help_ios',
        'help_android',
        'help_windows',        
    ];

    protected $casts = [
        'active_users_only' => 'boolean',
        'is_enabled' => 'boolean',
        'force_channel_join_enabled' => 'boolean',
        'card_payment_enabled' => 'boolean',
        'card_ai_auto_approve_enabled' => 'boolean',
        'card_sms_auto_approve_enabled' => 'boolean',
        'crypto_payment_enabled' => 'boolean',
    ];

    public function campaignsAvailable(): bool
    {
        return filled($this->bot_token) && $this->activation_state === self::ACTIVATED;
    }

    public function activationAfter(?string $token, bool $enabled, bool $webhookRegistered = false): ?string
    {
        if (blank($token)) {
            return null;
        }

        $state = $token === $this->bot_token ? $this->activation_state : null;
        if ($state === self::ACTIVATED || ($enabled && ($webhookRegistered || $state === self::WEBHOOK_READY))) {
            return self::ACTIVATED;
        }

        return $webhookRegistered ? self::WEBHOOK_READY : $state;
    }

    public function plans()
    {
        return $this->hasMany(UserBotPlan::class, 'setting_id');
    }

    public function smsDevices()
    {
        return $this->hasMany(
            UserBotSmsDevice::class,
            'setting_id'
        );
    }

}
