<?php

namespace Tests\Feature;

use App\Models\Job;
use App\Models\JobAppointment;
use App\Models\PartnerApiClient;
use App\Models\PartnerMemberAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PartnerV2IntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['partner_api.enabled'=>false,'partner_api.v2_enabled'=>true,
            'partner_api.webhooks_enabled'=>false,'partner_api.rate_limit_per_minute'=>120]);
    }

    private function user(string $role='customer'): User
    {
        return User::create(['name'=>'M3 fixture','email'=>uniqid('m3-',true).'@example.test',
            'password'=>Hash::make('Test-only-fixture-password-123!'),'role'=>$role,'account_status'=>'active']);
    }

    private function partner(array $scopes,?User $member=null): array
    {
        $client=PartnerApiClient::create(['name'=>'M3 fixture','slug'=>uniqid('m3-'),
            'api_token_hash'=>Hash::make('placeholder'),'token_hint'=>'fixture','scopes'=>$scopes,'active'=>true]);
        $token='tfp_'.$client->id.'_'.str_repeat('a',48);
        $client->forceFill(['api_token_hash'=>Hash::make($token)])->save();
        if ($member) {
            PartnerMemberAccount::create(['partner_api_client_id'=>$client->id,'user_id'=>$member->id,
                'external_member_id'=>'wp:25','membership_status'=>'active']);
        }
        return [$client,$token];
    }

    private function body(string $id='req-001'): array
    {
        return ['external_request_id'=>$id,'member_id'=>'wp:25','service_code'=>'plumbing',
            'description'=>'Fixture leaky faucet','address'=>'123 Synthetic Test Street'];
    }

    private function allScopes(): array
    {
        return ['integration:read','integration:write','integration:appointments:read','integration:appointments:request'];
    }

    public function test_v2_is_independently_gated_and_does_not_enable_v1(): void
    {
        [, $token]=$this->partner($this->allScopes());
        $this->getJson('/api/partner/v2/capabilities')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/partner/v2/capabilities')->assertOk()
            ->assertJsonPath('data.appointment_mutation','request_only');
        $this->withToken($token)->postJson('/api/partner/v1/service-requests',$this->body())->assertStatus(503);
        config(['partner_api.v2_enabled'=>false]);
        $this->withToken($token)->getJson('/api/partner/v2/capabilities')->assertStatus(503);
    }

    public function test_idempotency_and_activation_mapping_boundaries(): void
    {
        $customer=$this->user();
        [$client,$token]=$this->partner($this->allScopes(),$customer);
        $base='/api/partner/v2/service-requests';
        $id=$this->withToken($token)->postJson($base,$this->body())->assertCreated()->json('data.trustfix_job_id');
        $this->assertDatabaseHas('jobs',['id'=>$id,'customer_id'=>$customer->id,'status'=>'posted','agreed_price'=>null]);
        $this->postJson($base,$this->body())->assertOk()->assertJsonPath('idempotent_replay',true)->assertJsonPath('data.trustfix_job_id',$id);
        $this->postJson($base,array_merge($this->body(),['description'=>'Changed']))->assertStatus(409);
        $this->postJson($base,$this->body('bad')+['agreed_price'=>1])->assertUnprocessable();
        $this->assertDatabaseCount('jobs',1);
        $this->getJson($base.'?member_id=wp:25')->assertOk()->assertJsonCount(1,'data');
        $this->getJson($base.'?member_id=wp:99')->assertOk()->assertJsonCount(0,'data');
        $this->getJson($base.'/req-001')->assertOk()->assertJsonMissingPath('data.customer_id');
        PartnerMemberAccount::where('partner_api_client_id',$client->id)->update(['membership_status'=>'inactive']);
        $this->getJson($base.'/req-001')->assertNotFound();
        $this->getJson($base)->assertJsonCount(0,'data');
        $this->postJson($base,$this->body())->assertUnprocessable();
        $client->forceFill(['active'=>false])->save();
        $this->getJson('/api/partner/v2/capabilities')->assertUnauthorized();
    }

    public function test_cross_tenant_scope_and_v1_separation(): void
    {
        [, $token]=$this->partner($this->allScopes(),$this->user());
        [, $other]=$this->partner(['integration:read'],$this->user());
        [, $legacy]=$this->partner(['service_requests:read'],$this->user());
        $base='/api/partner/v2/service-requests';
        $this->withToken($token)->postJson($base,$this->body())->assertCreated();
        $this->withToken($other)->getJson($base.'/req-001')->assertNotFound();
        $this->getJson($base.'/req-001/appointments')->assertForbidden();
        $this->postJson($base,$this->body())->assertForbidden();
        $this->withToken($legacy)->getJson('/api/partner/v2/capabilities')->assertForbidden();
        config(['partner_api.enabled'=>true]);
        $this->withToken($token)->postJson('/api/partner/v1/service-requests',$this->body())->assertForbidden();
    }

    public function test_intents_do_not_create_or_change_bookings_and_stale_revision_is_denied(): void
    {
        $customer=$this->user(); $contractor=$this->user('handyman');
        [, $token]=$this->partner($this->allScopes(),$customer);
        $base='/api/partner/v2/service-requests';
        $jobId=$this->withToken($token)->postJson($base,$this->body())->assertCreated()->json('data.trustfix_job_id');
        $path=$base.'/req-001';
        $day=now('America/Denver')->addDays(3)->format('Y-m-d');
        $body=['external_intent_id'=>'intent-1','action'=>'request','timezone'=>'America/Denver',
            'start_local'=>$day.'T10:00','end_local'=>$day.'T11:00'];
        $this->postJson($path.'/appointment-intents',$body)->assertCreated()->assertJsonPath('data.booking_changed',false);
        $this->postJson($path.'/appointment-intents',$body)->assertOk()->assertJsonPath('idempotent_replay',true);
        $this->postJson($path.'/appointment-intents',array_merge($body,['end_local'=>$day.'T12:00']))->assertStatus(409);
        $this->assertDatabaseCount('job_appointments',0);
        $this->assertDatabaseHas('jobs',['id'=>$jobId,'status'=>'posted']);
        $job=Job::findOrFail($jobId); $job->update(['handyman_id'=>$contractor->id,'status'=>'accepted']);
        $visit=JobAppointment::create(['job_id'=>$jobId,'customer_id'=>$customer->id,'contractor_id'=>$contractor->id,
            'proposed_by'=>$contractor->id,'confirmed_by'=>$customer->id,'kind'=>'scheduled','status'=>'confirmed',
            'timezone'=>'UTC','starts_at'=>$day.' 18:00:00','ends_at'=>$day.' 19:00:00','revision'=>2]);
        $this->getJson($path.'/appointments')->assertOk()->assertJsonPath('data.0.status','confirmed')
            ->assertJsonMissingPath('data.0.customer_id')->assertJsonMissingPath('data.0.contractor_id');
        $cancel=['external_intent_id'=>'cancel-1','action'=>'cancel','appointment_id'=>$visit->id,'revision'=>1];
        $this->postJson($path.'/appointment-intents',$cancel)->assertStatus(409);
        $cancel['revision']=2;
        $this->postJson($path.'/appointment-intents',$cancel)->assertCreated()->assertJsonPath('data.booking_changed',false);
        $this->assertDatabaseHas('job_appointments',['id'=>$visit->id,'status'=>'confirmed','revision'=>2]);
        $this->getJson($path.'/appointment-intents')->assertOk()->assertJsonCount(2,'data');
        $this->getJson($path.'/events')->assertOk()->assertJsonMissingPath('data.0.metadata')->assertJsonMissingPath('data.0.description');
    }

    public function test_admin_role_is_not_customer_mapping_and_invalid_timezone_rejected(): void
    {
        [, $token]=$this->partner($this->allScopes(),$this->user('admin'));
        $base='/api/partner/v2/service-requests';
        // Admin account alone is not an eligible mapped customer.
        $this->withToken($token)->postJson($base,$this->body())->assertForbidden();
        [, $valid]=$this->partner($this->allScopes(),$this->user());
        $this->withToken($valid)->postJson($base,$this->body())->assertCreated();
        $day=now()->addDays(4)->format('Y-m-d');
        $this->postJson($base.'/req-001/appointment-intents',['external_intent_id'=>'bad','action'=>'request',
            'timezone'=>'Fake/Time','start_local'=>$day.'T10:00','end_local'=>$day.'T11:00'])->assertUnprocessable();
    }
}
