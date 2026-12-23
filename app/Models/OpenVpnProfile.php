<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class OpenVpnProfile extends Model
{
    protected $table = 'speedbox_openvpn_profiles';
    protected $guarded = ['id'];
    protected $hidden = ['material', 'identity'];
    protected $casts = ['material' => 'encrypted:array'];
}
