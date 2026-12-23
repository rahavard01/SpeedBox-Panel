<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class IpsecAccount extends Model
{
    protected $table = 'speedbox_ipsec_accounts';
    protected $primaryKey = 'user_id';
    public $incrementing = false;
    protected $guarded = [];
    protected $hidden = ['password'];
    protected $casts = ['password' => 'encrypted'];
}
