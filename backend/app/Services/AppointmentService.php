<?php

namespace App\Services;

use App\Models\Job;
use App\Models\JobActivity;
use App\Models\JobAppointment;
use App\Models\JobMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class AppointmentService
{
    public const ACTIVE = ['proposed', 'confirmed', 'in_progress'];
    public const SCHEDULABLE = ['accepted', 'in_progress'];

    public function participant(Job $job, User $actor): bool
    {
        return (int) $job->customer_id === (int) $actor->id ||
            (int) $job->handyman_id === (int) $actor->id;
    }

    public function canSchedule(Job $job): bool
    {
        return $job->customer_id && $job->handyman_id &&
            (int) $job->customer_id !== (int) $job->handyman_id &&
            in_array($job->status, self::SCHEDULABLE, true);
    }

    private function nowUtc(): string
    {
        return now('UTC')->format('Y-m-d H:i:s');
    }

    // All mutations acquire the job row first, then both participant rows in
    // ascending order. Competing appointments across jobs share those locks.
    private function lockParticipants(Job $job): void
    {
        $ids = array_values(array_unique(array_filter([(int) $job->customer_id, (int) $job->handyman_id])));
        sort($ids);
        foreach ($ids as $id) {
            User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        }
    }

    public function forParticipants(array $ids): Builder
    {
        return JobAppointment::query()->where(function (Builder $q) use ($ids) {
            $q->whereIn('customer_id', $ids)->orWhereIn('contractor_id', $ids);
        });
    }

    private function active(Job $job): ?JobAppointment
    {
        return JobAppointment::query()->where('job_id', $job->id)
            ->whereIn('status', self::ACTIVE)->lockForUpdate()->first();
    }

    private function conflict(Job $job, string $start, ?string $end, ?int $except = null, bool $starting = false): void
    {
        $query = $this->forParticipants([(int) $job->customer_id, (int) $job->handyman_id])
            ->where('job_id', '!=', $job->id)
            ->whereIn('status', ['confirmed', 'in_progress']);
        if ($except !== null) {
            $query->where('id', '!=', $except);
        }
        $query->where(function (Builder $q) use ($start, $end, $starting) {
            $q->where(function (Builder $overlap) use ($start, $end) {
                $overlap->where('starts_at', '<', $end ?? $start)
                    ->where(function (Builder $e) use ($start) {
                        $e->whereNull('ends_at')->orWhere('ends_at', '>', $start);
                    });
            });
            if ($starting) {
                // A visit that ran over still occupies both participants.
                $q->orWhere('status', 'in_progress');
            } else {
                // Immediate work has no planned end; it must be finished first.
                $q->orWhere(function (Builder $open) {
                    $open->where('status', 'in_progress')->whereNull('ends_at');
                });
            }
        });
        abort_if($query->lockForUpdate()->first(['id']) !== null, 409,
            'That time conflicts with another appointment. Choose a different time.');
    }

    private function log(Job $job, User $actor, JobAppointment $appointment, string $event, ?array $before = null): void
    {
        $description = 'Visit #'.$appointment->id.' '.str_replace('_', ' ', $event).'.';
        JobActivity::create([
            'job_id' => $job->id, 'user_id' => $actor->id,
            'activity_type' => 'appointment_'.$event, 'description' => $description,
            'metadata' => ['before' => $before, 'appointment' => $appointment->payload()],
        ]);
        JobMessage::create([
            'job_id' => $job->id, 'sender_user_id' => null,
            'message' => $description, 'message_type' => 'system',
        ]);
    }

    private function create(Job $job, User $actor, array $data, string $event): JobAppointment
    {
        $appointment = JobAppointment::create(array_merge([
            'job_id' => $job->id, 'customer_id' => $job->customer_id,
            'contractor_id' => $job->handyman_id, 'proposed_by' => $actor->id,
            'revision' => 1,
        ], $data));
        $this->log($job, $actor, $appointment, $event);
        return $appointment;
    }

    private function revise(Job $job, User $actor, JobAppointment $appointment, array $changes, string $event): JobAppointment
    {
        $before = $appointment->payload();
        $appointment->update(array_merge($changes, ['revision' => (int) $appointment->revision + 1]));
        $this->log($job, $actor, $appointment, $event, $before);
        return $appointment;
    }

    public function proposal(Job $job, User $actor, array $data): JobAppointment
    {
        abort_unless($this->participant($job, $actor), 403);
        abort_unless($this->canSchedule($job), 409, 'An accepted or active assigned job is required.');
        $this->lockParticipants($job);
        abort_if($this->active($job), 409, 'Finish, cancel or reschedule the existing visit first.');
        [$start, $end] = AppointmentTime::interval($data);
        $this->conflict($job, $start, $end);
        return $this->create($job, $actor, [
            'kind' => 'scheduled', 'status' => 'proposed', 'timezone' => $data['timezone'],
            'starts_at' => $start, 'ends_at' => $end,
        ], 'proposed');
    }

    public function change(Job $job, User $actor, int $id, string $action, array $data): JobAppointment
    {
        abort_unless($this->participant($job, $actor), 403);
        $this->lockParticipants($job);
        $appointment = JobAppointment::query()->where('job_id', $job->id)->lockForUpdate()->findOrFail($id);
        abort_unless((int)$appointment->customer_id === (int)$job->customer_id &&
            (int)$appointment->contractor_id === (int)$job->handyman_id, 409, 'Job participants changed.');
        abort_unless((int)$appointment->revision === (int)$data['revision'], 409, 'This visit changed. Refresh first.');
        if ($action === 'cancel') {
            abort_unless(in_array($appointment->status, ['proposed', 'confirmed'], true), 409, 'Only a planned visit can be cancelled.');
            return $this->revise($job, $actor, $appointment, ['status' => 'cancelled'], 'cancelled');
        }
        if ($action === 'finish') {
            abort_unless((int)$job->handyman_id === (int)$actor->id, 403);
            abort_unless($appointment->status === 'in_progress', 409, 'Only a started visit can be finished.');
            return $this->finish($job, $actor, $appointment);
        }
        abort_unless($this->canSchedule($job), 409, 'Scheduling is unavailable while the job is on hold or closed.');
        abort_unless(in_array($appointment->status, ['proposed', 'confirmed'], true), 409, 'This visit is not editable.');
        if ($action === 'confirm') {
            abort_unless($appointment->status === 'proposed', 409, 'There is no proposal to confirm.');
            abort_if((int)$appointment->proposed_by === (int)$actor->id, 403, 'The other participant must confirm this proposal.');
            abort_if($appointment->starts_at <= $this->nowUtc(), 409, 'The proposed start has passed. Reschedule first.');
            $this->conflict($job, $appointment->starts_at, $appointment->ends_at, (int)$appointment->id);
            return $this->revise($job, $actor, $appointment, ['status' => 'confirmed', 'confirmed_by' => $actor->id], 'confirmed');
        }
        abort_unless($action === 'reschedule', 404);
        [$start, $end] = AppointmentTime::interval($data);
        $this->conflict($job, $start, $end, (int)$appointment->id);
        return $this->revise($job, $actor, $appointment, [
            'kind' => 'scheduled', 'status' => 'proposed', 'proposed_by' => $actor->id,
            'confirmed_by' => null, 'timezone' => $data['timezone'],
            'starts_at' => $start, 'ends_at' => $end,
        ], 'rescheduled');
    }

    // Called INSIDE the existing job transaction, AFTER its funding guard.
    // An accepted job's first start uses the existing /jobs/{id}/start endpoint.
    public function start(Job $job, User $actor): JobAppointment
    {
        abort_unless((int)$job->handyman_id === (int)$actor->id, 403);
        abort_unless($this->canSchedule($job), 409, 'An active assigned job is required.');
        $this->lockParticipants($job);
        $active = $this->active($job);
        abort_if($active && $active->status === 'in_progress', 409, 'A visit is already in progress.');
        $now = $this->nowUtc();
        if ($active && $active->status === 'confirmed') {
            $earliest = now('UTC')->addMinutes(30)->format('Y-m-d H:i:s');
            abort_if($active->starts_at > $earliest, 409, 'This confirmed visit is more than 30 minutes away. Reschedule or cancel it first.');
            $end = max($active->ends_at, now('UTC')->addSecond()->format('Y-m-d H:i:s'));
            $this->conflict($job, min($now, $active->starts_at), $end, (int)$active->id, true);
            return $this->revise($job, $actor, $active, [
                'status' => 'in_progress', 'actual_started_at' => $now,
            ], 'started');
        }
        $this->conflict($job, $now, now('UTC')->addSecond()->format('Y-m-d H:i:s'), null, true);
        if ($active) {
            $this->revise($job, $actor, $active, ['status' => 'cancelled'], 'superseded_by_immediate_work');
        }
        return $this->create($job, $actor, [
            'kind' => 'immediate', 'status' => 'in_progress', 'timezone' => 'UTC',
            'starts_at' => $now, 'actual_started_at' => $now,
        ], 'immediate_started');
    }

    private function finish(Job $job, User $actor, JobAppointment $appointment): JobAppointment
    {
        $now = $this->nowUtc();
        $changes = ['status' => 'finished', 'actual_ended_at' => $now];
        if ($appointment->kind === 'immediate') {
            $changes['ends_at'] = $now;
        }
        return $this->revise($job, $actor, $appointment, $changes, 'finished');
    }

    // Job-level terminal transitions reconcile live appointments. Completion
    // finishes a started visit, never marks an unstarted visit as completed.
    public function close(Job $job, User $actor, string $status): void
    {
        $this->lockParticipants($job);
        foreach (JobAppointment::query()->where('job_id', $job->id)
            ->whereIn('status', self::ACTIVE)->lockForUpdate()->get() as $appointment) {
            if ($status === 'completed' && $appointment->status === 'in_progress') {
                $this->finish($job, $actor, $appointment);
            } else {
                $changes = ['status' => 'cancelled'];
                if ($appointment->actual_started_at) {
                    $changes['actual_ended_at'] = $this->nowUtc();
                    if ($appointment->kind === 'immediate') {
                        $changes['ends_at'] = $changes['actual_ended_at'];
                    }
                }
                $this->revise($job, $actor, $appointment, $changes, 'closed_with_job');
            }
        }
    }
}
