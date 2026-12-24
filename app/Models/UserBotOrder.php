<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserBotOrder extends Model
{
    public function save(array $options = [])
    {
        // Include the guard and INSERT in one transaction even for crypto orders.
        return \Illuminate\Support\Facades\DB::transaction(fn () => parent::save($options));
    }

    protected static function booted(): void
    {
        static::created(function (self $order) {
            if ($order->order_type === 'store') \App\Services\Store\Store::attach($order);
        });
        static::updated(function (self $order) {
            if ($order->order_type === 'store') {
                if ($order->wasChanged('status')) \App\Services\Store\Store::syncPayment($order);
                return;
            }
            if ($order->status !== 'done' || !$order->payment_confirmed_at ||
                !$order->wasChanged(['status','payment_confirmed_at'])) return;
            $setting=(int)$order->setting_id;
            $session=(int)$order->session_id;
            \Illuminate\Support\Facades\DB::afterCommit(static function () use ($setting,$session) {
                try {
                    app(\App\Services\Growth\GiftSettlement::class)->purchased($setting,$session);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('growth.gift_purchase',['type'=>$e::class]);
                }
                try {
                    \App\Services\Growth\FriendContest::purchased($setting, $session);
                } catch (\Throwable $e) {
                    // A committed sale must succeed even if reconciliation needs a retry.
                    \Illuminate\Support\Facades\Log::warning('growth.purchase',['type'=>$e::class]);
                }
            });
        });
        static::creating(function (self $order) {
            if ($order->order_type === 'store') {
                $session = UserBotSession::where('setting_id',$order->setting_id)->find($order->session_id);
                $payload = $order->payload ?: [];
                // Snapshot the buyer when ordering. A later login must not rename past purchases.
                $payload['store_username'] = $session?->is_logged_in && $session->account_email
                    ? str_replace('@','-',preg_replace('/\.com$/i','',$session->account_email)) : null;
                $payload['telegram_username'] = $session?->telegram_username;
                $order->payload = $payload;
            }
            \App\Services\UserBot\BotUsername::bindOrder($order);
            app(\App\Services\UserBot\UserBotReservationGuard::class)->prepare($order);
            \App\Services\WireGuardCapacity::reserve($order);
        });
    }

    protected $fillable = [
        'setting_id',
        'offer_id',
        'first_campaign_id',
        'first_base_amount',
        'offer_receipt_deadline',
        'session_id',
        'order_type',
        'order_code',
        'plan_key',
        'account_email',
        'requested_email',
        'traffic_gb',
        'amount',
        'card_sms_payable_amount',
        'card_sms_unique_extra',
        'card_sms_expires_at',
        'card_sms_match_key',
        'card_sms_paid_at',
        'card_processing_token',
        'card_processing_source',
        'card_processing_started_at',
        'card_processing_attempts',
        'card_processing_error',
        'payment_method',
        'crypto_asset',
        'crypto_network',
        'crypto_wallet_address',
        'crypto_amount',
        'crypto_base_amount',
        'crypto_unique_extra',
        'crypto_tx_hash',
        'crypto_expires_at',
        'crypto_paid_at',
        'crypto_meta',
        'bsc_start_block',
        'bsc_last_checked_block',
        'status',
        'receipt_file_id',
        'receipt_file_unique_id',
        'receipt_submitted_at',
        'payload',
        'admin_note',
        'approved_at',
        'payment_confirmed_at',
        'rejected_at',
    ];

    protected $casts = [
        'traffic_gb' => 'integer',
        'offer_id' => 'integer',
        'first_campaign_id' => 'integer',
        'first_base_amount' => 'integer',
        'amount' => 'integer',
        'card_sms_payable_amount' => 'integer',
        'card_sms_unique_extra' => 'integer',
        'card_sms_expires_at' => 'datetime',
        'card_sms_paid_at' => 'datetime',
        'card_processing_started_at' => 'datetime',
        'card_processing_attempts' => 'integer',
        'offer_receipt_deadline' => 'immutable_datetime',
        'receipt_submitted_at' => 'datetime',
        'payload' => 'array',
        'approved_at' => 'datetime',
        'payment_confirmed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'crypto_amount' => 'decimal:6',
        'crypto_base_amount' => 'decimal:6',
        'crypto_unique_extra' => 'decimal:8',
        'crypto_expires_at' => 'datetime',
        'crypto_paid_at' => 'datetime',
        'crypto_meta' => 'array',
        'bsc_start_block' => 'integer',
        'bsc_last_checked_block' => 'integer',
    ];
}
