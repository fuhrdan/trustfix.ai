<?php

namespace Tests\Feature;

use App\Models\CalendarConnection;
use App\Models\CalendarEventLink;
use App\Models\Job;
use App\Models\JobAppointment;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2027,1,15)->setTime(12,0));
        config(['trustfix.frontend_url'=>'https://trustfix.example.test',
            'calendar_sync.redirect_uri'=>'https://trustfix.example.test/calendar_connections.php',
            'calendar_sync.enabled'=>true]);
        foreach (['google','microsoft'] as $provider) {
            config(['calendar_sync.providers.'.$provider=>[
                'enabled'=>true,'client_id'=>'fixture-client','client_secret'=>'fixture-not-a-real-secret',
            ]]);
        }
    }

    private function user(string $role='customer'): User
    {
        $user=User::create(['name'=>'Fixture user','email'=>uniqid('m4-',true).'@example.test',
            'role'=>$role,'account_status'=>'active','password'=>Hash::make('Synthetic-password-123!')]);
        $user->forceFill(['email_verified_at'=>now()])->save();
        return $user;
    }

    private function connection(User $user,string $provider): CalendarConnection
    {
        return CalendarConnection::create(['user_id'=>$user->id,'provider'=>$provider,'status'=>'connected',
            'identity_hash'=>hash('sha256','fixture'),'access_token'=>'fixture-access-token',
            'refresh_token'=>'fixture-refresh-token','token_expires_at'=>now()->addHours(2),'next_sync_at'=>now()]);
    }

    private function visit(User $customer,string $status='confirmed'): JobAppointment
    {
        $contractor=$this->user('handyman');
        $job=Job::create(['customer_id'=>$customer->id,'handyman_id'=>$contractor->id,
            'status'=>'accepted','address'=>'Private synthetic address','lat'=>0,'lng'=>0,
            'initial_description'=>'Private fixture description','skills'=>['general']]);
        return JobAppointment::create(['job_id'=>$job->id,'customer_id'=>$customer->id,'contractor_id'=>$contractor->id,
            'proposed_by'=>$customer->id,'confirmed_by'=>$contractor->id,'kind'=>'scheduled','status'=>$status,
            'timezone'=>'America/Denver','starts_at'=>'2027-01-16 17:00:00','ends_at'=>'2027-01-16 18:00:00','revision'=>2]);
    }

    public function test_oauth_state_is_bound_to_user_provider_single_use_and_tokens_are_encrypted(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token'=>Http::response(['access_token'=>'test-access','refresh_token'=>'test-refresh',
                'token_type'=>'Bearer','expires_in'=>3600,'scope'=>'openid https://www.googleapis.com/auth/calendar.events.owned']),
            'https://openidconnect.googleapis.com/v1/userinfo'=>Http::response(['sub'=>'synthetic-provider-user']),
        ]);
        $user=$this->user(); $other=$this->user();
        $base='/api/calendar/connections';
        $this->getJson($base)->assertUnauthorized();
        $this->actingAs($user,'api');
        $start=$this->postJson($base.'/google/start')->assertOk()->json();
        parse_str(parse_url($start['authorize_url'],PHP_URL_QUERY),$query);
        $this->assertSame('S256',$query['code_challenge_method']);
        $this->assertSame($start['state'],$query['state']);
        $body=['state'=>$start['state'],'code'=>'fixture-code'];
        $this->actingAs($other,'api')->postJson($base.'/google/finish',$body)->assertUnprocessable();
        $this->actingAs($user,'api')->postJson($base.'/microsoft/finish',$body)->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson($base.'/google/finish',$body)->assertOk()->assertJsonPath('status','connected');
        Http::assertSent(function (HttpRequest $r) use ($query) {
            return $r->url()==='https://oauth2.googleapis.com/token' &&
                rtrim(strtr(base64_encode(hash('sha256',$r['code_verifier'],true)),'+/','-_'),'=')===$query['code_challenge'];
        });
        $this->postJson($base.'/google/finish',$body)->assertUnprocessable();
        $stored=DB::table('calendar_connections')->where('user_id',$user->id)->first();
        $this->assertNotSame('test-refresh',$stored->refresh_token);
        $this->assertNotSame('test-access',$stored->access_token);
        $this->getJson($base)->assertOk()->assertJsonPath('providers.0.status','connected')
            ->assertJsonMissingPath('providers.0.access_token')->assertJsonMissingPath('providers.0.refresh_token');
        $this->postJson($base.'/google/disconnect')->assertOk();
        $this->assertDatabaseHas('calendar_connections',['user_id'=>$user->id,'status'=>'disconnected','refresh_token'=>null,'access_token'=>null]);
    }

    public function test_google_creates_once_updates_and_deletes_only_owned_confirmed_visits(): void
    {
        $user=$this->user(); $this->connection($user,'google');
        $visit=$this->visit($user); $this->visit($user,'proposed'); $this->visit($this->user());
        $remote=null; $creates=0; $updates=0; $deletes=0;
        Http::fake(function (HttpRequest $r) use (&$remote,&$creates,&$updates,&$deletes) {
            $this->assertStringStartsWith('https://www.googleapis.com/calendar/v3/calendars/primary/events',$r->url());
            if ($r->method()==='GET') { return $remote?Http::response($remote):Http::response([],404); }
            if ($r->method()==='POST') {
                $creates++;
                $this->assertSame('2027-01-16T17:00:00Z',$r['start']['dateTime']);
                $this->assertStringNotContainsString('Private synthetic address',json_encode($r->data()));
                $this->assertStringNotContainsString('Private fixture description',json_encode($r->data()));
                $remote=['id'=>$r['id'],'extendedProperties'=>$r['extendedProperties'],'etag'=>'"fixture"'];
                return Http::response($remote,201);
            }
            if ($r->method()==='PATCH') { $updates++; return Http::response($remote); }
            $this->assertSame('DELETE',$r->method()); $deletes++; $remote=null; return Http::response(null,204);
        });
        $sync=app(CalendarSyncService::class);
        $sync->run(); $this->assertSame(1,$creates);
        $this->assertDatabaseCount('calendar_event_links',1);
        $this->travel(4)->minutes(); $sync->run();
        $this->assertSame(1,$creates); $this->assertSame(0,$updates);
        $visit->update(['starts_at'=>'2027-01-16 19:00:00','ends_at'=>'2027-01-16 20:00:00','revision'=>3]);
        $this->travel(4)->minutes(); $sync->run();
        $this->assertSame(1,$updates);
        $visit->update(['status'=>'cancelled','revision'=>4]);
        $this->travel(4)->minutes(); $sync->run();
        $this->assertSame(1,$deletes);
        $this->assertDatabaseHas('calendar_event_links',['job_appointment_id'=>$visit->id,'status'=>'removed']);
    }

    public function test_microsoft_recovers_a_lost_create_response_using_the_owned_marker(): void
    {
        $user=$this->user(); $this->connection($user,'microsoft'); $visit=$this->visit($user);
        $remote=null; $creates=0; $updates=0;
        Http::fake(function (HttpRequest $r) use (&$remote,&$creates,&$updates) {
            $this->assertStringStartsWith('https://graph.microsoft.com/v1.0/me/',$r->url());
            if ($r->method()==='GET') { return Http::response(['value'=>$remote?[$remote]:[]]); }
            if ($r->method()==='POST') {
                $creates++;
                $this->assertNotEmpty($r['transactionId']);
                $this->assertSame('UTC',$r['start']['timeZone']);
                $remote=['id'=>'fixture-immutable-id','singleValueExtendedProperties'=>$r['singleValueExtendedProperties']];
                return Http::response([],503); // provider stored event, response lost
            }
            $this->assertSame('PATCH',$r->method()); $updates++; return Http::response($remote);
        });
        $sync=app(CalendarSyncService::class);
        $this->assertSame(1,$sync->run()['errors']);
        $this->travel(6)->minutes(); $this->assertSame(1,$sync->run()['synced']);
        $this->assertSame(1,$creates); $this->assertSame(1,$updates);
        $this->assertDatabaseHas('calendar_event_links',['job_appointment_id'=>$visit->id,'status'=>'synced','remote_event_id'=>'fixture-immutable-id']);
    }

    public function test_m4_disabled_and_revoked_tokens_do_not_change_bookings(): void
    {
        $user=$this->user(); $c=$this->connection($user,'google'); $visit=$this->visit($user);
        $c->forceFill(['token_expires_at'=>now()->subMinute()])->save();
        Http::fake(['https://oauth2.googleapis.com/token'=>Http::response(['error'=>'invalid_grant'],400)]);
        config(['calendar_sync.enabled'=>false]);
        $sync=app(CalendarSyncService::class);
        $this->assertSame(0,$sync->run()['connections']);
        Http::assertNothingSent();
        $this->actingAs($user,'api')->postJson('/api/calendar/connections/google/start')->assertStatus(503);
        config(['calendar_sync.enabled'=>true]);
        $this->assertSame(1,$sync->run()['errors']);
        $this->assertDatabaseHas('calendar_connections',['id'=>$c->id,'status'=>'reconnect_required','access_token'=>null,'refresh_token'=>null]);
        $this->assertDatabaseHas('job_appointments',['id'=>$visit->id,'status'=>'confirmed','revision'=>2]);
    }

    public function test_admin_only_account_cannot_export_all_customer_calendars(): void
    {
        $this->actingAs($this->user('admin'),'api')->getJson('/api/calendar/connections')->assertForbidden();
        Http::assertNothingSent();
    }
}
