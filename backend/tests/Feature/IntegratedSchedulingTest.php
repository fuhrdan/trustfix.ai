<?php

namespace Tests\Feature;

use App\Models\Job;
use App\Models\JobAppointment;
use App\Models\User;
use App\Services\AppointmentTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IntegratedSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(now()->setDate(2027, 1, 15)->setTime(12, 0));
    }

    private function user(string $role): User
    {
        $user = User::create([
            'name' => 'Schedule fixture',
            'email' => uniqid('schedule-', true).'@example.test',
            'password' => Hash::make('Fixture-password-123!'),
            'role' => $role, 'account_status' => 'active',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        return $user;
    }

    private function job(User $customer, User $contractor): Job
    {
        return Job::create([
            'customer_id' => $customer->id, 'handyman_id' => $contractor->id,
            'status' => 'accepted', 'address' => 'Denver, CO',
            'lat' => 39.7, 'lng' => -104.9, 'initial_description' => 'Test repair', 'skills' => ['general'],
        ]);
    }

    private function path(Job $job): string
    {
        return '/api/jobs/'.$job->id.'/appointments';
    }

    private function proposedTime(string $start = '2027-01-16T10:00', string $end = '2027-01-16T11:00'): array
    {
        return ['start_local' => $start, 'end_local' => $end, 'timezone' => 'America/Denver'];
    }

    public function test_proposal_confirmation_privacy_and_reschedule(): void
    {
        $customer = $this->user('customer');
        $contractor = $this->user('handyman');
        $other = $this->user('customer');
        $job = $this->job($customer, $contractor);
        $path = $this->path($job);
        $this->actingAs($customer, 'api');
        $id = $this->postJson($path, $this->proposedTime())->assertCreated()
            ->assertJsonPath('starts_at', '2027-01-16T17:00:00Z')
            ->assertJsonPath('status', 'proposed')->json('id');
        $this->postJson("$path/$id/confirm", ['revision'=>1])->assertForbidden();
        $this->actingAs($other, 'api');
        $this->getJson($path)->assertForbidden();
        $this->postJson("$path/$id/confirm", ['revision'=>1])->assertForbidden();
        $this->getJson('/api/calendar/appointments?from=2027-01-15&to=2027-01-22&timezone=UTC')
            ->assertOk()->assertJsonCount(0, 'appointments');
        $this->actingAs($contractor, 'api');
        $this->postJson("$path/$id/confirm", ['revision'=>1])->assertOk()->assertJsonPath('status', 'confirmed');
        $this->getJson('/api/calendar/appointments?from=2027-01-15&to=2027-01-22&timezone=UTC')
            ->assertOk()->assertJsonCount(1, 'appointments');
        $this->postJson("$path/$id/reschedule", $this->proposedTime('2027-01-17T12:00','2027-01-17T13:00') + ['revision'=>2])
            ->assertOk()->assertJsonPath('status','proposed')->assertJsonPath('revision',3);
        $this->actingAs($customer, 'api');
        $this->postJson("$path/$id/confirm", ['revision'=>2])->assertStatus(409);
        $this->postJson("$path/$id/confirm", ['revision'=>3])->assertOk();
        $this->postJson("$path/$id/cancel", ['revision'=>4])->assertOk()->assertJsonPath('status','cancelled');
        $this->assertSame('accepted', $job->fresh()->status);
        $this->assertDatabaseHas('job_activities', ['job_id'=>$job->id,'activity_type'=>'appointment_rescheduled']);
    }

    public function test_overlap_rechecked_at_confirmation_and_adjacent_allowed(): void
    {
        $contractor = $this->user('handyman');
        $a = $this->user('customer');
        $b = $this->user('customer');
        $one = $this->job($a,$contractor);
        $two = $this->job($b,$contractor);
        $this->actingAs($a,'api');
        $first = $this->postJson($this->path($one), $this->proposedTime())->assertCreated()->json('id');
        $this->actingAs($b,'api');
        $second = $this->postJson($this->path($two), $this->proposedTime())->assertCreated()->json('id');
        $this->actingAs($contractor,'api');
        $this->postJson($this->path($one)."/$first/confirm", ['revision'=>1])->assertOk();
        $this->postJson($this->path($two)."/$second/confirm", ['revision'=>1])->assertStatus(409);
        $this->postJson($this->path($two)."/$second/reschedule", $this->proposedTime('2027-01-16T11:00','2027-01-16T12:00')+['revision'=>1])->assertOk();
        $this->actingAs($b,'api');
        $this->postJson($this->path($two)."/$second/confirm", ['revision'=>2])->assertOk();
    }

    public function test_immediate_start_and_followup_visit_keep_job_lifecycle_separate(): void
    {
        $customer = $this->user('customer');
        $contractor = $this->user('handyman');
        $job = $this->job($customer,$contractor);
        $path = $this->path($job);
        $this->actingAs($contractor,'api');
        $this->postJson('/api/jobs/'.$job->id.'/start')->assertOk();
        $this->assertSame('in_progress', $job->fresh()->status);
        $visit = JobAppointment::where('job_id',$job->id)->firstOrFail();
        $this->assertSame('immediate',$visit->kind);
        $this->assertNotNull($visit->actual_started_at);
        $this->postJson($path.'/start-next')->assertStatus(409);
        $this->postJson("$path/{$visit->id}/finish", ['revision'=>1])->assertOk();
        $this->assertSame('in_progress', $job->fresh()->status);
        $this->postJson($path.'/start-next')->assertCreated();
        $this->postJson('/api/jobs/'.$job->id.'/complete')->assertOk();
        $this->assertSame(2, JobAppointment::where('job_id',$job->id)->where('status','finished')->count());
        $this->assertSame('completed',$job->fresh()->status);
    }

    public function test_funding_guard_denial_does_not_write_visit(): void
    {
        $customer = $this->user('customer');
        $contractor = $this->user('handyman');
        $job = $this->job($customer,$contractor);
        // Real unpaid reserved installment; no Stripe network or mocks.
        $paymentId = DB::table('payments')->insertGetId([
            'job_id'=>$job->id, 'customer_id'=>$customer->id, 'contractor_id'=>$contractor->id,
            'amount_cents'=>10000, 'platform_fee_cents'=>1000, 'currency'=>'usd',
            'status'=>'requires_payment_method',
        ]);
        $agreementId = DB::table('payment_agreements')->insertGetId([
            'job_id'=>$job->id, 'customer_id'=>$customer->id, 'contractor_id'=>$contractor->id,
            'version'=>1, 'agreement_kind'=>'initial', 'policy_version'=>'fixture',
            'payment_model'=>'fixture', 'currency'=>'usd', 'amount_cents'=>10000,
            'platform_fee_cents'=>1000, 'platform_fee_basis_points'=>1000,
            'scope_snapshot'=>'{}', 'scope_sha256'=>str_repeat('a',64),
            'schedule_snapshot'=>'{}', 'included_change_orders'=>'[]',
            'agreement_sha256'=>str_repeat('b',64), 'created_by_actor_id'=>$customer->id,
        ]);
        DB::table('payment_installments')->insert([
            'payment_agreement_id'=>$agreementId, 'payment_id'=>$paymentId,
            'payable_key'=>'fixture-payable', 'sequence'=>1, 'milestone_key'=>'fixture',
            'collection_trigger'=>'fixture', 'amount_cents'=>10000, 'platform_fee_cents'=>1000,
            'currency'=>'usd', 'transfer_group'=>'fixture-transfer', 'installment_sha256'=>str_repeat('c',64),
        ]);
        $this->actingAs($contractor,'api')->postJson('/api/jobs/'.$job->id.'/start')->assertStatus(409);
        $this->assertDatabaseCount('job_appointments',0);
        $this->assertSame('accepted',$job->fresh()->status);
    }

    public function test_different_job_cannot_mutate_appointment_and_close_cancels_proposal(): void
    {
        $customer = $this->user('customer');
        $contractor = $this->user('handyman');
        $job = $this->job($customer,$contractor);
        $other = $this->job($customer,$contractor);
        $this->actingAs($customer,'api');
        $id = $this->postJson($this->path($job), $this->proposedTime())->assertCreated()->json('id');
        $this->postJson($this->path($other)."/$id/cancel",['revision'=>1])->assertNotFound();
        $this->postJson('/api/jobs/'.$job->id.'/cancel')->assertOk();
        $this->assertDatabaseHas('job_appointments',['id'=>$id,'status'=>'cancelled']);
    }

    public function test_daylight_saving_gap_and_fold_are_rejected(): void
    {
        foreach (['2027-03-14T02:30','2027-11-07T01:30'] as $invalid) {
            try {
                AppointmentTime::local($invalid,'America/Denver','start_local');
                self::fail('Ambiguous or nonexistent time was accepted.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('start_local',$e->errors());
            }
        }
        self::assertSame('2027-03-14 09:30:00', AppointmentTime::local('2027-03-14T03:30','America/Denver','start_local')->format('Y-m-d H:i:s'));
    }
}
