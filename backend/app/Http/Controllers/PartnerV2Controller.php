<?php

namespace App\Http\Controllers;

use App\Models\Job;
use App\Models\JobActivity;
use App\Models\JobAppointment;
use App\Models\JobMessage;
use App\Models\PartnerApiClient;
use App\Models\PartnerMemberAccount;
use App\Models\PartnerServiceRequest;
use App\Models\PartnerV2Operation;
use App\Models\User;
use App\Services\AppointmentTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PartnerV2Controller extends Controller
{
    private const ID = 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/';
    private const SERVICES = [
        'general'=>'General home repair', 'plumbing'=>'Plumbing',
        'electrical'=>'Electrical', 'drywall'=>'Drywall', 'flooring'=>'Flooring',
    ];
    private const JOB_EVENTS = [
        'partner_service_request_created','job_posted','job_accepted','job_started',
        'job_completed','job_cancelled','job_status_changed',
    ];
    private const APPOINTMENT_EVENTS = [
        'appointment_proposed','appointment_rescheduled','appointment_confirmed',
        'appointment_cancelled','appointment_finished','appointment_started',
        'appointment_immediate_started','appointment_superseded_by_immediate_work',
        'appointment_closed_with_job','partner_appointment_intent_received',
    ];

    private function client(Request $request): PartnerApiClient
    {
        $client = $request->attributes->get('partner_client');
        abort_unless($client instanceof PartnerApiClient, 401);
        return $client;
    }

    private function lockClient(Request $request, string $scope): PartnerApiClient
    {
        $client = PartnerApiClient::query()->lockForUpdate()->findOrFail($this->client($request)->id);
        abort_unless($client->active, 401, 'Integration credential revoked.');
        abort_unless(hash_equals((string)$client->api_token_hash, (string)$this->client($request)->api_token_hash),401,'Integration credential rotated.');
        abort_unless($client->hasScope($scope), 403, 'Integration permission revoked.');
        return $client;
    }

    private function jsonInput(Request $request, array $rules): array
    {
        abort_unless($request->isJson(),415,'Use application/json.');
        // Reject unknown properties rather than silently accepting privileged fields.
        $input = $request->json()->all();
        if (array_diff(array_keys($input),array_keys($rules))) {
            throw ValidationException::withMessages(['body'=>'Unexpected request field.']);
        }
        return Validator::make($input,$rules)->validate();
    }

    private function fingerprint(array $fields): string
    {
        ksort($fields);
        return hash('sha256',json_encode($fields,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    // Every v2 read joins BOTH the mapping's tenant and the current job owner.
    // Deactivated, removed, or inconsistent mappings become invisible.
    private function owned(PartnerApiClient $client): Builder
    {
        return PartnerServiceRequest::query()
            ->join('partner_member_accounts as m3_member','m3_member.id','=','partner_service_requests.partner_member_account_id')
            ->join('users as m3_user','m3_user.id','=','m3_member.user_id')
            ->join('jobs as m3_job','m3_job.id','=','partner_service_requests.job_id')
            ->where('partner_service_requests.partner_api_client_id',$client->id)
            ->where('m3_member.partner_api_client_id',$client->id)
            ->where('m3_member.membership_status','active')
            ->where('m3_user.account_status','active')
            ->whereColumn('m3_job.customer_id','m3_member.user_id')
            ->select('partner_service_requests.*')
            ->with(['memberAccount:id,external_member_id,user_id','job:id,customer_id,status']);
    }

    private function find(PartnerApiClient $client, string $id, bool $lock = false): PartnerServiceRequest
    {
        $query = $this->owned($client)->where('partner_service_requests.external_request_id',$id);
        if ($lock) { $query->lockForUpdate(); }
        $record = $query->firstOrFail();
        // Case-insensitive database collations must not reinterpret partner IDs.
        abort_unless(hash_equals((string)$record->external_request_id,$id),404);
        return $record;
    }

    private function present(PartnerServiceRequest $record): array
    {
        return [
            'external_request_id'=>$record->external_request_id,
            'member_id'=>$record->memberAccount->external_member_id,
            'trustfix_job_id'=>(int)$record->job_id,
            'status'=>$record->job->status,
            'created_at'=>$record->created_at?->utc()->toIso8601String(),
            // Deliberately relative; use deployment's trusted hosted base.
            'job_path'=>'/job_workspace.php?id='.(int)$record->job_id,
            'schedule_path'=>'/schedule_job.php?id='.(int)$record->job_id,
        ];
    }

    private function page($paginator, callable $present): array
    {
        return [
            'data'=>$paginator->getCollection()->map($present)->values(),
            'pagination'=>[
                'page'=>$paginator->currentPage(),'per_page'=>$paginator->perPage(),
                'has_more'=>$paginator->hasMorePages(),
            ],
        ];
    }

    private function paging(Request $request): array
    {
        return $request->validate(['page'=>['sometimes','integer','min:1','max:10000'],
            'per_page'=>['sometimes','integer','min:1','max:100']]);
    }

    public function capabilities(Request $request)
    {
        $scopes = array_values(array_intersect((array)$this->client($request)->scopes,
            ['integration:read','integration:write','integration:appointments:read','integration:appointments:request']));
        return response()->json(['data'=>[
            'api_version'=>'2','scopes'=>$scopes,'appointment_mutation'=>'request_only',
            'event_delivery'=>'poll','webhooks'=>false,'maximum_page_size'=>100,
            'hosted_authentication_required'=>true,
        ]]);
    }

    public function services()
    {
        $rows = [];
        foreach (self::SERVICES as $code=>$name) { $rows[] = ['code'=>$code,'name'=>$name]; }
        return response()->json(['data'=>$rows]);
    }

    public function index(Request $request)
    {
        $page = $this->paging($request);
        $validated = $request->validate(['member_id'=>['sometimes','string',self::ID]]);
        $query = $this->owned($this->client($request));
        if (isset($validated['member_id'])) { $query->where('m3_member.external_member_id',$validated['member_id']); }
        return response()->json($this->page($query->orderByDesc('partner_service_requests.id')->simplePaginate($page['per_page']??25),
            fn(PartnerServiceRequest $r)=>$this->present($r)));
    }

    public function show(Request $request, string $externalRequestId)
    {
        return response()->json(['data'=>$this->present($this->find($this->client($request),$externalRequestId))]);
    }

    public function store(Request $request)
    {
        $input = $this->jsonInput($request,[
            'external_request_id'=>['required','string',self::ID],
            'member_id'=>['required','string',self::ID],
            'service_code'=>['required','string',Rule::in(array_keys(self::SERVICES))],
            'description'=>['required','string','max:5000'],
            'address'=>['required','string','max:500'],
        ]);
        // Validate after TrimStrings, and make the exact effective data idempotent.
        $body = [
            'external_request_id'=>$input['external_request_id'],'member_id'=>$input['member_id'],
            'service_code'=>$input['service_code'],'description'=>trim($input['description']),'address'=>trim($input['address']),
        ];
        abort_if($body['description']==='' || $body['address']==='',422,'Address and description are required.');
        [$record,$replay] = DB::transaction(function () use ($request,$body) {
            $client = $this->lockClient($request,'integration:write');
            $member = PartnerMemberAccount::query()->where('partner_api_client_id',$client->id)
                ->where('external_member_id',$body['member_id'])->where('membership_status','active')->lockForUpdate()->first();
            abort_unless($member && hash_equals((string)$member->external_member_id,$body['member_id']),422,'No authorized active member mapping exists.');
            $user = User::query()->lockForUpdate()->find($member->user_id);
            abort_unless($user && $user->account_status==='active' && $user->hasAnyRole(['customer','company']),403,'The mapped account cannot create service requests.');
            $existing = PartnerServiceRequest::query()->where('partner_api_client_id',$client->id)
                ->where('external_request_id',$body['external_request_id'])->lockForUpdate()->first();
            if ($existing) {
                $receipt = PartnerV2Operation::query()->where('partner_service_request_id',$existing->id)
                    ->where('operation','create')->first();
                abort_unless($receipt && (int)$existing->partner_member_account_id===(int)$member->id &&
                    hash_equals($receipt->request_fingerprint,$this->fingerprint($body)),409,
                    'Request identifier already used for a different payload or API version.');
                $record = $this->find($client,$body['external_request_id']);
                return [$record,true];
            }
            $job = Job::create([
                'customer_id'=>$user->id,'status'=>'posted','address'=>$body['address'],
                'lat'=>0,'lng'=>0,'initial_description'=>$body['description'],
                'skills'=>[$body['service_code']],
            ]);
            $record = PartnerServiceRequest::create([
                'partner_api_client_id'=>$client->id,'partner_member_account_id'=>$member->id,
                'job_id'=>$job->id,'external_request_id'=>$body['external_request_id'],'last_status_at'=>now(),
            ]);
            PartnerV2Operation::create(['partner_service_request_id'=>$record->id,'operation'=>'create',
                'external_operation_id'=>$body['external_request_id'],'request_fingerprint'=>$this->fingerprint($body)]);
            $this->log($job,'partner_service_request_created','Service request submitted through an authorized partner integration.',[
                'partner_client_id'=>$client->id,'external_request_id'=>$record->external_request_id,'api_version'=>2,
            ]);
            return [$record->load(['job','memberAccount']),false];
        },3);
        return response()->json(['data'=>$this->present($record),'idempotent_replay'=>$replay],$replay?200:201);
    }

    private function appointmentPayload(JobAppointment $a): array
    {
        // Explicit allowlist; never expose actor IDs, address, contact, payments.
        return array_intersect_key($a->payload(),array_flip([
            'id','kind','status','timezone','starts_at','ends_at','actual_started_at','actual_ended_at','revision',
        ]));
    }

    public function appointments(Request $request, string $externalRequestId)
    {
        $page = $this->paging($request);
        $record = $this->find($this->client($request),$externalRequestId);
        $query = JobAppointment::query()->where('job_id',$record->job_id)
            ->where('customer_id',$record->memberAccount->user_id)->orderByDesc('id');
        return response()->json($this->page($query->simplePaginate($page['per_page']??25),
            fn(JobAppointment $a)=>$this->appointmentPayload($a)));
    }

    private function utc(?string $date): ?string
    {
        return $date === null ? null : str_replace(' ','T',$date).'Z';
    }

    private function intentPayload(PartnerV2Operation $intent): array
    {
        return [
            'external_intent_id'=>$intent->external_operation_id,'action'=>$intent->action,'status'=>'received',
            'booking_changed'=>false,'appointment_id'=>$intent->target_appointment_id===null?null:(int)$intent->target_appointment_id,
            'revision'=>$intent->target_revision===null?null:(int)$intent->target_revision,
            'timezone'=>$intent->timezone,'starts_at'=>$this->utc($intent->starts_at),'ends_at'=>$this->utc($intent->ends_at),
            'created_at'=>$intent->created_at?->utc()->toIso8601String(),
        ];
    }

    public function intents(Request $request,string $externalRequestId)
    {
        $page = $this->paging($request);
        $record = $this->find($this->client($request),$externalRequestId);
        $query = PartnerV2Operation::query()->where('partner_service_request_id',$record->id)
            ->where('operation','intent')->orderByDesc('id');
        return response()->json($this->page($query->simplePaginate($page['per_page']??25),
            fn(PartnerV2Operation $o)=>$this->intentPayload($o)));
    }

    public function requestAppointment(Request $request,string $externalRequestId)
    {
        $body = $this->jsonInput($request,[
            'external_intent_id'=>['required','string',self::ID],
            'action'=>['required',Rule::in(['request','reschedule','cancel'])],
            'appointment_id'=>['required_if:action,reschedule,cancel','prohibited_if:action,request','integer','min:1'],
            'revision'=>['required_if:action,reschedule,cancel','prohibited_if:action,request','integer','min:1'],
            'start_local'=>['required_unless:action,cancel','prohibited_if:action,cancel','string','size:16'],
            'end_local'=>['required_unless:action,cancel','prohibited_if:action,cancel','string','size:16'],
            'timezone'=>['required_unless:action,cancel','prohibited_if:action,cancel','string','max:64'],
        ]);
        $normalized = [
            'external_intent_id'=>$body['external_intent_id'],'action'=>$body['action'],
            'appointment_id'=>isset($body['appointment_id'])?(int)$body['appointment_id']:null,
            'revision'=>isset($body['revision'])?(int)$body['revision']:null,
            'start_local'=>$body['start_local']??null,'end_local'=>$body['end_local']??null,'timezone'=>$body['timezone']??null,
        ];
        [$intent,$replay] = DB::transaction(function () use ($request,$externalRequestId,$normalized) {
            $client = $this->lockClient($request,'integration:appointments:request');
            // Target job lock protects revision check from concurrent M2 changes.
            $record = $this->find($client,$externalRequestId,true);
            $job = Job::query()->lockForUpdate()->findOrFail($record->job_id);
            $existing = PartnerV2Operation::query()->where('partner_service_request_id',$record->id)
                ->where('operation','intent')->where('external_operation_id',$normalized['external_intent_id'])->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_fingerprint,$this->fingerprint($normalized)),409,'Intent identifier already used with different data.');
                return [$existing,true];
            }
            abort_unless(in_array($job->status,['posted','requested','accepted','in_progress'],true),409,'This job is on hold or closed.');
            abort_if(PartnerV2Operation::where('partner_service_request_id',$record->id)->where('operation','intent')->count()>=50,
                409,'Intent history limit reached. Use the hosted job workspace.');
            if ($normalized['appointment_id']!==null) {
                $target = JobAppointment::query()->where('job_id',$job->id)->where('customer_id',$record->memberAccount->user_id)
                    ->lockForUpdate()->findOrFail($normalized['appointment_id']);
                abort_unless((int)$target->revision===$normalized['revision'] && in_array($target->status,['proposed','confirmed'],true),409,'Appointment changed or is no longer a planned visit.');
            }
            [$start,$end] = $normalized['action']==='cancel' ? [null,null] : AppointmentTime::interval($normalized);
            $intent = PartnerV2Operation::create([
                'partner_service_request_id'=>$record->id,'operation'=>'intent',
                'external_operation_id'=>$normalized['external_intent_id'],'request_fingerprint'=>$this->fingerprint($normalized),
                'action'=>$normalized['action'],'target_appointment_id'=>$normalized['appointment_id'],'target_revision'=>$normalized['revision'],
                'timezone'=>$normalized['timezone'],'starts_at'=>$start,'ends_at'=>$end,
            ]);
            $description = 'Partner requested an appointment '.$normalized['action'].' (not a confirmed booking).';
            if ($start) { $description .= ' Preferred window: '.$start.' to '.$end.' UTC ('.$normalized['timezone'].').'; }
            if ($normalized['appointment_id']) { $description .= ' Visit #'.$normalized['appointment_id'].' revision '.$normalized['revision'].'.'; }
            $this->log($job,'partner_appointment_intent_received',$description,[
                'partner_client_id'=>$client->id,'intent'=>$this->intentPayload($intent),
            ]);
            return [$intent,false];
        },3);
        // A receipt is not a calendar reservation, a consent or a status mutation.
        return response()->json(['data'=>$this->intentPayload($intent),'idempotent_replay'=>$replay],$replay?200:201);
    }

    public function events(Request $request,string $externalRequestId)
    {
        $page = $this->paging($request);
        $client = $this->client($request);
        $record = $this->find($client,$externalRequestId);
        $types = self::JOB_EVENTS;
        if ($client->hasScope('integration:appointments:read')) { $types = array_merge($types,self::APPOINTMENT_EVENTS); }
        $query = JobActivity::query()->where('job_id',$record->job_id)->whereIn('activity_type',$types)->orderByDesc('id');
        return response()->json($this->page($query->simplePaginate($page['per_page']??25),function(JobActivity $a) {
            // Only facts from the allowlisted activity log. No free-text or raw metadata.
            return ['event_id'=>'job-activity-'.(int)$a->id,'type'=>$a->activity_type,
                'occurred_at'=>$a->created_at?->utc()->toIso8601String()];
        }));
    }

    private function log(Job $job,string $type,string $description,array $metadata): void
    {
        JobActivity::create(['job_id'=>$job->id,'user_id'=>null,'activity_type'=>$type,
            'description'=>$description,'metadata'=>$metadata]);
        JobMessage::create(['job_id'=>$job->id,'sender_user_id'=>null,'message'=>$description,'message_type'=>'system']);
    }
}
