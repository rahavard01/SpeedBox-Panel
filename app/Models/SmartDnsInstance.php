<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsTo, HasMany};

final class SmartDnsInstance extends Model
{
    protected $table = 'speedbox_smart_dns_instances';
    protected $guarded = ['id'];
    protected $casts = [
        'enabled' => 'boolean', 'configuration' => 'array', 'last_synced_at' => 'datetime', 'ingress_instance_id' => 'integer',
        'certificate_config' => 'encrypted:array', 'recovery_certificate' => 'encrypted:array',
    ];
    protected $hidden = ['owner_id', 'certificate_config', 'recovery_certificate'];
    protected $appends = ['certificate'];

    protected static function booted(): void
    {
        static::updated(function (self $host) {
            $before = $host->getOriginal('configuration') ?? [];
            $after = $host->configuration ?? [];
            $modeChanged = !empty($before['managed_tunnel']) !== !empty($after['managed_tunnel'])
                || !empty($before['relay_address']) !== !empty($after['relay_address']);
            if ($modeChanged || $host->wasChanged(['managed_server_id', 'owner_id', 'ingress_instance_id', 'dns_secondary', 'doh_host'])) {
                \App\Services\SmartDnsNetworkBinding::rememberTopology($host);
                if ($host->wasChanged(['managed_server_id', 'owner_id', 'doh_host'])) {
                    foreach (self::where('ingress_instance_id', $host->id)->get() as $parent) {
                        \App\Services\SmartDnsNetworkBinding::rememberTopology($parent);
                    }
                }
            }
        });
        static::updating(function (self $host) {
            if ($host->isDirty(['managed_server_id', 'owner_id', 'dns_primary', 'doh_host', 'doh_port', 'ingress_instance_id', 'enabled'])) {
                $host->proof_epoch = bin2hex(random_bytes(16));
            }
        });
    }

    public function getCertificateAttribute(): array
    {
        if ($this->configuration['managed_tunnel'] ?? null) {
            return array_replace($this->ingress?->getCertificateAttribute() ?? [], ['reusable' => false]);
        }
        $settings = $this->certificate_config;
        return \App\Services\ManagedServiceCertificate::publicSettings($settings) + [
            'reuse_source_id' => $settings['reuse_source_id'] ?? null,
            'reusable' => $this->doh_host && $this->certificateForOtherIngress($this->doh_host) !== null,
        ];
    }

    public function certificateForOtherIngress(string $domain): ?array
    {
        if (($this->configuration['managed_tunnel'] ?? null) || $this->doh_host !== $domain || ($this->certificate_config['mode'] ?? null) === 'reuse_smartdns') return null;
        return \App\Services\ManagedServiceCertificate::backup($this->recovery_certificate, $domain);
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(ManagedServer::class, 'managed_server_id');
    }

    public function ingress(): BelongsTo
    {
        return $this->belongsTo(self::class, 'ingress_instance_id');
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(V2User::class, 'smart_dns_instance_id')->where('service_type', 'smartdns');
    }

    public function isReady(): bool
    {
        return $this->enabled && $this->status === 'ready' && $this->last_synced_at?->gt(now()->subMinutes(3));
    }
}
