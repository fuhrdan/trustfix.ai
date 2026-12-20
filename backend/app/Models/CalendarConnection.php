<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarConnection extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['identity_hash','access_token','refresh_token','state_hash','code_verifier','token_expires_at','state_expires_at'];
    protected $casts = [
        'access_token'=>'encrypted',
        'refresh_token'=>'encrypted',
        'code_verifier'=>'encrypted',
        'token_expires_at'=>'datetime',
        'state_expires_at'=>'datetime',
        'next_sync_at'=>'datetime',
        'last_sync_at'=>'datetime',
    ];
}
