<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class UserBotAccount extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $hidden = ['account_sub_link'];
    protected $casts = ['user_id' => 'integer', 'session_id' => 'integer'];
}
