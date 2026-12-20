<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CalendarEventLink extends Model
{
    protected $guarded = ['id'];
    protected $hidden = ['event_key','remote_event_id','applied_hash'];
    protected $casts = ['retry_at'=>'datetime','last_attempt_at'=>'datetime','last_success_at'=>'datetime'];
}
