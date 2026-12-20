<?php

namespace App\Services;

use App\Models\CalendarConnection;
use App\Models\CalendarEventLink;
use App\Models\JobAppointment;
use App\Models\Job;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CalendarSyncService
{
    public function __construct(private CalendarProvider $provider) {}

    // A polling reconciliation journal; no provider request runs in the
    // scheduling transaction. Never lock a job or appointment for provider I/O.
    public function run(int $limit=1): array
    {
        $enabled=array_values(array_filter(['google','microsoft'],fn($p)=>CalendarProvider::ready($p)));
        $summary=['connections'=>0,'synced'=>0,'removed'=>0,'errors'=>0];
        if (!$enabled || app()->isDownForMaintenance()) { return $summary; }
        CalendarConnection::whereNotNull('state_expires_at')->where('state_expires_at','<=',now())
            ->update(['state_hash'=>null,'state_expires_at'=>null,'code_verifier'=>null]);
        $ids=CalendarConnection::where('status','connected')->whereIn('provider',$enabled)
            ->where(fn($q)=>$q->whereNull('next_sync_at')->orWhere('next_sync_at','<=',now()))
            ->orderBy('next_sync_at')->orderBy('id')->limit(max(1,min(10,$limit)))->pluck('id');
        foreach ($ids as $id) {
            $linkIds=$this->claim((int)$id);
            if ($linkIds===null) { continue; }
            $summary['connections']++;
            $network=0;
            foreach ($linkIds as $linkId) {
                if ($network>=3) { break; } // bound provider operations per cycle
                $result=$this->reconcile((int)$id,(int)$linkId);
                if ($result==='stopped') { break; }
                if ($result!=='unchanged') { $network++; }
                if (array_key_exists($result,$summary)) { $summary[$result]++; }
                if ($result==='errors') { break; } // respect provider backoff
            }
        }
        return $summary;
    }

    private function usable(CalendarConnection $c): bool
    {
        if ($c->status!=='connected' || !CalendarProvider::ready($c->provider)) { return false; }
        $user=User::find($c->user_id);
        if (!$user || $user->account_status!=='active' || !$user->hasAnyRole(['customer','handyman','company'])) {
            $c->forceFill(['status'=>'reconnect_required','access_token'=>null,'refresh_token'=>null,
                'token_expires_at'=>null,'last_error'=>'account_inactive','next_sync_at'=>null])->save();
            return false;
        }
        return true;
    }

    // Commit new event keys before any external write, even if the worker dies
    // after the provider accepted a request but before its response was saved.
    private function claim(int $id): ?array
    {
        return DB::transaction(function () use ($id) {
            $c=CalendarConnection::lockForUpdate()->find($id);
            if (!$c || !$this->usable($c) || $c->next_sync_at?->isFuture()) { return null; }
            $c->forceFill(['next_sync_at'=>now()->addMinutes(2)])->save();
            $userId=(int)$c->user_id;
            $appointments=JobAppointment::query()->join('jobs as calendar_job','calendar_job.id','=','job_appointments.job_id')
                ->where('job_appointments.kind','scheduled')
                ->whereIn('job_appointments.status',['confirmed','in_progress','finished'])
                ->where('job_appointments.ends_at','>',now('UTC')->format('Y-m-d H:i:s'))
                ->where('calendar_job.status','!=','cancelled')
                ->where(function ($q) use ($userId) {
                    $q->where(fn($s)=>$s->where('job_appointments.customer_id',$userId)->where('calendar_job.customer_id',$userId))
                        ->orWhere(fn($s)=>$s->where('job_appointments.contractor_id',$userId)->where('calendar_job.handyman_id',$userId));
                })
                ->whereNotExists(function ($q) use ($id) {
                    $q->selectRaw('1')->from('calendar_event_links')
                        ->whereColumn('calendar_event_links.job_appointment_id','job_appointments.id')
                        ->where('calendar_connection_id',$id);
                })->orderBy('job_appointments.starts_at')->limit(15)->pluck('job_appointments.id');
            foreach ($appointments as $appointment) {
                CalendarEventLink::create(['calendar_connection_id'=>$id,'job_appointment_id'=>$appointment,
                    'event_key'=>bin2hex(random_bytes(16)),'status'=>'pending','retry_at'=>now()]);
            }
            $links=CalendarEventLink::where('calendar_connection_id',$id)
                ->where(fn($q)=>$q->whereNull('retry_at')->orWhere('retry_at','<=',now()))
                ->orderBy('retry_at')->orderBy('id')->limit(30)->pluck('id')->all();
            if (!$links) { $c->forceFill(['last_sync_at'=>now()])->save(); }
            return $links;
        });
    }

    private function desired(CalendarConnection $c,CalendarEventLink $link): ?array
    {
        $a=JobAppointment::find($link->job_appointment_id);
        if (!$a || $a->kind!=='scheduled' || !in_array($a->status,['confirmed','in_progress','finished'],true)
            || !$a->starts_at || !$a->ends_at || $a->ends_at <= $a->starts_at) {
            return null;
        }
        $job=Job::find($a->job_id);
        $user=(int)$c->user_id;
        if (!$job || $job->status==='cancelled' || !(
            ((int)$a->customer_id===$user && (int)$job->customer_id===$user) ||
            ((int)$a->contractor_id===$user && (int)$job->handyman_id===$user))) {
            return null;
        }
        return [
            'start'=>str_replace(' ','T',(string)$a->starts_at),
            'end'=>str_replace(' ','T',(string)$a->ends_at),
            'url'=>rtrim((string)config('trustfix.frontend_url'),'/').'/job_workspace.php?id='.(int)$a->job_id,
        ];
    }

    private function success(CalendarConnection $c,CalendarEventLink $link,string $status,?string $hash): void
    {
        $link->forceFill(['status'=>$status,'applied_hash'=>$hash,'attempts'=>0,'last_success_at'=>now(),
            'last_error'=>null,'retry_at'=>now()->addMinutes(3)])->save();
        $c->forceFill(['last_sync_at'=>now(),'last_error'=>null])->save();
    }

    private function defer(CalendarEventLink $link,int $minutes=3): void
    {
        $link->forceFill(['retry_at'=>now()->addMinutes($minutes)])->save();
    }

    private function rotate(CalendarEventLink $link): void
    {
        // A previous Google ID may be a tombstone. A new generation is only
        // allocated after deletion/absence of a previously known remote event.
        $link->forceFill(['event_key'=>bin2hex(random_bytes(16)),'remote_event_id'=>null,
            'applied_hash'=>null,'status'=>'pending','attempts'=>0,'last_attempt_at'=>null,
            'last_error'=>null,'retry_at'=>now()])->save();
    }

    private function reconcile(int $id,int $linkId): string
    {
        return DB::transaction(function () use ($id,$linkId) {
            $c=CalendarConnection::lockForUpdate()->find($id);
            if (!$c || !$this->usable($c)) { return 'stopped'; }
            $link=CalendarEventLink::where('calendar_connection_id',$id)->lockForUpdate()->find($linkId);
            if (!$link || $link->retry_at?->isFuture()) { return 'unchanged'; }
            $visit=$this->desired($c,$link);
            $hash=$visit?hash('sha256',json_encode($visit,JSON_THROW_ON_ERROR)):null;
            if (($visit && $link->status==='synced' && $link->applied_hash===$hash) ||
                (!$visit && $link->status==='removed')) {
                $this->defer($link);
                $c->forceFill(['last_sync_at'=>now()])->save();
                return 'unchanged';
            }
            if ($visit && $link->status==='removed') {
                $this->rotate($link);
                return 'unchanged';
            }
            try {
                $token=$this->provider->access($c);
                $remote=$this->provider->lookup($c->provider,$token,$link->event_key,$link->remote_event_id);
                if (!$visit) {
                    if ($remote) { $this->provider->delete($c->provider,$token,$link->event_key,$remote); }
                    elseif (!$link->remote_event_id &&
                        ($link->last_attempt_at??$link->created_at)->gt(now()->subDay())) {
                        // A prior create could have timed out and not be visible
                        // yet. Recheck for a day before retiring an uncertain key.
                        $this->defer($link,10);
                        return 'deferred';
                    }
                    $link->remote_event_id=null;
                    $this->success($c,$link,'removed',null);
                    return 'removed';
                }
                // Recheck after the remote lookup; a booking may have changed
                // while a provider was responding. The next cycle handles any race.
                if ($this->desired($c,$link)!==$visit) {
                    $this->defer($link,1);
                    return 'deferred';
                }
                if ($remote) {
                    $this->provider->update($c->provider,$token,$link->event_key,$remote,$visit);
                    $link->remote_event_id=$remote['id'];
                } elseif ($link->remote_event_id) {
                    // User deleted the previous known event. Do not reuse a
                    // tombstone. Persist new key now, create in the next cycle.
                    $this->rotate($link);
                    return 'deferred';
                } else {
                    $link->last_attempt_at=now();
                    $link->save();
                    $link->remote_event_id=$this->provider->create($c->provider,$token,$link->event_key,$visit);
                }
                $this->success($c,$link,'synced',$hash);
                return 'synced';
            } catch (CalendarSyncException $e) {
                $attempts=min(20,$link->attempts+1);
                $delay=max($e->delay,min(21600,300*(2**min(6,$attempts-1))));
                $link->forceFill(['status'=>'error','last_error'=>$e->reason,'attempts'=>$attempts,
                    'retry_at'=>now()->addSeconds($delay)])->save();
                $changes=['last_error'=>$e->reason,'next_sync_at'=>now()->addSeconds($delay)];
                if ($e->reconnect) {
                    $changes+=['status'=>'reconnect_required','access_token'=>null,'refresh_token'=>null,
                        'token_expires_at'=>null];
                }
                $c->forceFill($changes)->save();
                return 'errors';
            }
        });
    }
}
