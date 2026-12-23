<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class OutlineProfile extends Model
{
    protected $table = 'speedbox_outline_profiles';
    protected $guarded = ['id'];
    protected $hidden = ['secret'];
    protected $casts = ['secret' => 'encrypted'];
}
