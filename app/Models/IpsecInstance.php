<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

final class IpsecInstance extends Model
{
    public const PROTOCOLS = ['ikev2', 'l2tp'];

    protected $table = 'speedbox_ipsec_instances';
    protected $guarded = ['id'];
    protected $attributes = ['listen_ip' => ''];
    protected $hidden = ['owner_id', 'psk', 'radius_secret', 'certificate_config', 'recovery_certificate', 'route_mode', 'tunnel_id', 'listen_ip'];
    protected $appends = ['certificate'];
    protected $casts = [
        'protocols' => 'array', 'dns' => 'array', 'enabled' => 'boolean',
        'last_synced_at' => 'datetime', 'psk' => 'encrypted', 'radius_secret' => 'encrypted',
        'certificate_config' => 'encrypted:array', 'recovery_certificate' => 'encrypted:array',
    ];

    public function getCertificateAttribute(): array
    {
        return \App\Services\ManagedServiceCertificate::publicSettings($this->certificate_config);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class, 'managed_server_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(IpsecAccount::class, 'instance_id');
    }

    public function supports(string $protocol): bool
    {
        return in_array($protocol, $this->protocols, true);
    }

    public function isReady(string $protocol): bool
    {
        return $this->supports($protocol) && $this->enabled && $this->status === 'ready'
            && $this->last_synced_at?->gt(now()->subMinutes(3));
    }
}
