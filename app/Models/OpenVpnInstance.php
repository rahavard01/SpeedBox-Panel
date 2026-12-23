<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class OpenVpnInstance extends Model
{
    protected $table = 'speedbox_openvpn_instances';
    protected $guarded = ['id'];
    protected $hidden = ['pki', 'owner_id'];
    protected $casts = ['pki' => 'encrypted:array', 'dns' => 'array', 'enabled' => 'boolean', 'last_synced_at' => 'datetime'];

    public function nodes()
    {
        return $this->hasMany(OpenVpnNode::class, 'instance_id');
    }

    public function accounts()
    {
        return $this->hasMany(V2User::class, 'openvpn_instance_id')->where('service_type', 'openvpn');
    }

    public function isReady(): bool
    {
        return $this->enabled && $this->status === 'ready' &&
            $this->nodes()->where('desired', true)->where('last_seen_at', '>', now()->subSeconds(45))->exists();
    }
}
