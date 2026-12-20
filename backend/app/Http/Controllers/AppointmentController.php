<?php

namespace App\Http\Controllers;

use App\Models\Job;
use App\Models\JobAppointment;
use App\Services\AppointmentService;
use App\Services\AppointmentTime;
use App\Services\PaymentAgreementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AppointmentController extends Controller
{
    public function __construct(private readonly AppointmentService $appointments) {}

    private function details(Request $request): array
    {
        return $request->validate([
            'start_local' => ['required', 'string', 'size:16'],
            'end_local' => ['required', 'string', 'size:16'],
            'timezone' => ['required', 'string', 'max:64'],
        ]);
    }

    public function show($id)
    {
        $actor = auth('api')->user();
        $job = Job::findOrFail($id);
        $participant = $this->appointments->participant($job, $actor);
        abort_unless($participant || $actor->hasRole('admin'), 403);
        $query = JobAppointment::query()->where('job_id', $job->id);
        $records = $query->orderByDesc('id')->paginate(50);
        $active = JobAppointment::query()->where('job_id', $job->id)
            ->whereIn('status', AppointmentService::ACTIVE)->first();
        return response()->json([
            'job_id' => $job->id, 'job_status' => $job->status,
            'actor_id' => $actor->id, 'participant' => $participant,
            'can_schedule' => $participant && $this->appointments->canSchedule($job),
            'can_start' => (int) $job->handyman_id === (int) $actor->id &&
                $actor->hasAnyRole(['handyman', 'company']) && $this->appointments->canSchedule($job),
            'can_finish' => (int)$job->handyman_id === (int)$actor->id,
            'active' => $active?->payload(),
            'appointments' => $records->through(fn(JobAppointment $a) => $a->payload()),
        ]);
    }

    public function store(Request $request, $id)
    {
        $data = $this->details($request);
        $appointment = DB::transaction(fn() => $this->appointments->proposal(
            Job::query()->lockForUpdate()->findOrFail($id), auth('api')->user(), $data
        ), 3);
        return response()->json($appointment->payload(), 201);
    }

    public function action(Request $request, $id, $appointmentId, $action)
    {
        abort_unless(in_array($action, ['confirm', 'reschedule', 'cancel', 'finish'], true), 404);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        if ($action === 'reschedule') {
            $data += $this->details($request);
        }
        $appointment = DB::transaction(fn() => $this->appointments->change(
            Job::query()->lockForUpdate()->findOrFail($id), auth('api')->user(),
            (int)$appointmentId, $action, $data
        ), 3);
        return response()->json($appointment->payload());
    }

    public function startNext($id)
    {
        $actor = auth('api')->user();
        abort_unless($actor->hasAnyRole(['handyman', 'company']), 403);
        $appointment = DB::transaction(function () use ($id, $actor) {
            $job = Job::query()->lockForUpdate()->findOrFail($id);
            abort_unless((int)$job->handyman_id === (int)$actor->id, 403);
            abort_unless($job->status === 'in_progress', 409, 'Start an accepted job using the job start action.');
            app(PaymentAgreementService::class)->assertJobStatusChangeAllowed((int)$job->id, 'in_progress');
            return $this->appointments->start($job, $actor);
        }, 3);
        return response()->json($appointment->payload(), 201);
    }

    public function calendar(Request $request)
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
            'timezone' => ['required', 'string', 'max:64'],
        ]);
        // Exclusive end date, bounded to 42 days. Times are converted to UTC.
        $from = AppointmentTime::local($data['from'].'T00:00', $data['timezone'], 'from');
        $to = AppointmentTime::local($data['to'].'T00:00', $data['timezone'], 'to');
        abort_if($to <= $from || $to->getTimestamp() - $from->getTimestamp() > 43 * 86400, 422, 'Choose a range of at most 42 days.');
        $start = $from->format('Y-m-d H:i:s');
        $end = $to->format('Y-m-d H:i:s');
        $actorId = (int) auth('api')->id();
        $query = $this->appointments->forParticipants([$actorId])
            ->whereHas('job', function (Builder $q) use ($actorId) {
                $q->where(function (Builder $job) use ($actorId) {
                    $job->where('customer_id', $actorId)->orWhere('handyman_id', $actorId);
                });
            })
            ->where(function (Builder $q) use ($start, $end) {
                $q->where(function (Builder $planned) use ($start, $end) {
                    $planned->where('starts_at', '<', $end)
                        ->where(function (Builder $last) use ($start) {
                            $last->where('ends_at', '>=', $start)->orWhereNull('ends_at');
                        });
                })->orWhere(function (Builder $actual) use ($start, $end) {
                    $actual->whereNotNull('actual_started_at')->where('actual_started_at', '<', $end)
                        ->where(function (Builder $last) use ($start) {
                            $last->where('actual_ended_at', '>=', $start)->orWhereNull('actual_ended_at');
                        });
                });
            })->with('job:id,status')->orderBy('starts_at');
        $records = $query->limit(501)->get();
        abort_if($records->count() > 500, 422, 'Too many visits; select a smaller date range.');
        return response()->json(['appointments' => $records->map(fn(JobAppointment $a) =>
            $a->payload() + ['job_status' => $a->job->status]
        )]);
    }
}
