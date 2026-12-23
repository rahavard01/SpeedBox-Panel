<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

final class OutlineInstance extends Model
{
    protected $table = 'speedbox_outline_instances';
    protected $guarded = ['id'];
    protected $hidden = ['owner_id'];
    protected $casts = ['enabled' => 'boolean', 'last_synced_at' => 'datetime'];

    public function server(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class, 'managed_server_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(V2User::class, 'outline_instance_id')->where('service_type', 'outline');
    }

    public const DEPLOYED_STATES = ['ready', 'queued', 'failed'];

    // Existing subscriptions survive a late sync. New sales still require isReady().
    public function servesExisting(): bool
    {
        return $this->enabled && $this->last_synced_at !== null && in_array($this->status, self::DEPLOYED_STATES, true);
    }

    public function isReady(): bool
    {
        return $this->enabled && $this->status === 'ready' && $this->last_synced_at?->gt(now()->subMinutes(3));
    }
}
