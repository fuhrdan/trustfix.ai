<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobAppointment extends Model
{
    protected $fillable = [
        'job_id', 'customer_id', 'contractor_id', 'proposed_by', 'confirmed_by',
        'kind', 'status', 'timezone', 'starts_at', 'ends_at', 'actual_started_at',
        'actual_ended_at', 'revision',
    ];

    // Date-time columns contain UTC strings, never database-session local time.
    public function payload(): array
    {
        $result = $this->only([
            'id', 'job_id', 'customer_id', 'contractor_id', 'proposed_by',
            'confirmed_by', 'kind', 'status', 'timezone', 'revision',
        ]);
        foreach (['starts_at', 'ends_at', 'actual_started_at', 'actual_ended_at'] as $key) {
            $value = $this->getAttribute($key);
            $result[$key] = $value === null ? null : str_replace(' ', 'T', (string) $value).'Z';
        }
        $result['revision'] = (int) $result['revision'];
        return $result;
    }

    public function job()
    {
        return $this->belongsTo(Job::class);
    }
}
