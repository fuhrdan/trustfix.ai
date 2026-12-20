<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerV2Operation extends Model
{
    protected $table = 'partner_v2_operations';

    protected $fillable = [
        'partner_service_request_id', 'operation', 'external_operation_id',
        'request_fingerprint', 'action', 'target_appointment_id', 'target_revision',
        'timezone', 'starts_at', 'ends_at',
    ];
    protected $hidden = ['request_fingerprint'];
}
