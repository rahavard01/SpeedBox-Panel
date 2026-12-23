<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class UserBotOffer extends Model
{
    public const REMOVED = 'removed';

    public function scopeListed(Builder $query): Builder
    {
        return $query->where('mode', '<>', self::REMOVED)
            ->where('kind', 'percent')->whereBetween('percent', [1, 99]);
    }

    // Preserve the installed schema and the links from previously issued orders.
    protected $attributes = ['kind' => 'percent', 'prices' => '[]'];

    protected $fillable = [
        'setting_id', 'title', 'mode', 'percent', 'code', 'scope',
        'plan_keys', 'capacity', 'buyer_limit', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'plan_keys' => 'array',
        'starts_at' => 'immutable_datetime',
        'ends_at' => 'immutable_datetime',
        'percent' => 'integer',
        'capacity' => 'integer',
        'buyer_limit' => 'integer',
    ];
}
