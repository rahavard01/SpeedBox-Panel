<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class OpenVpnNode extends Model
{
    protected $table = 'speedbox_openvpn_nodes';
    protected $guarded = ['id'];
    protected $hidden = ['material'];
    protected $casts = ['material' => 'encrypted:array', 'desired' => 'boolean', 'last_seen_at' => 'datetime'];

    public function instance()
    {
        return $this->belongsTo(OpenVpnInstance::class, 'instance_id');
    }

    public function server()
    {
        return $this->belongsTo(ManagedServer::class, 'managed_server_id');
    }

    public function ingress()
    {
        return $this->belongsTo(ManagedServer::class, 'ingress_server_id');
    }
}
