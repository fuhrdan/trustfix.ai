<?php

namespace App\Http\Controllers;

use App\Models\CalendarConnection;
use App\Models\CalendarEventLink;
use App\Services\CalendarProvider;
use App\Services\CalendarSyncException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CalendarConnectionController extends Controller
{
    private function userId(Request $request): int
    {
        $user=$request->user('api');
        abort_unless($user && $user->hasAnyRole(['customer','handyman','company']),403,
            'Only participating customer or contractor accounts can connect a calendar.');
        return (int)$user->id;
    }

    private function validateProvider(string $provider): void
    {
        abort_unless(in_array($provider,['google','microsoft'],true),404);
    }

    private function json(array $data,int $status=200)
    {
        return response()->json($data,$status)->header('Cache-Control','private, no-store');
    }

    public function index(Request $request)
    {
        $userId=$this->userId($request);
        $rows=[];
        foreach (['google','microsoft'] as $provider) {
            $c=CalendarConnection::where('user_id',$userId)->where('provider',$provider)->first();
            $counts=$c?CalendarEventLink::where('calendar_connection_id',$c->id)
                ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status')->all():[];
            $rows[]=['provider'=>$provider,'available'=>CalendarProvider::ready($provider),
                'status'=>$c?->status??'disconnected','last_sync_at'=>$c?->last_sync_at?->toIso8601String(),
                'last_error'=>$c?->last_error,'counts'=>$counts];
        }
        return $this->json(['providers'=>$rows,'enabled'=>(bool)config('calendar_sync.enabled')]);
    }

    public function start(Request $request,string $provider,CalendarProvider $adapter)
    {
        $userId=$this->userId($request);
        $this->validateProvider($provider);
        abort_unless(CalendarProvider::ready($provider),503,'This calendar provider is not configured.');
        $state=bin2hex(random_bytes(32));
        $verifier=bin2hex(random_bytes(32));
        $connection=CalendarConnection::firstOrCreate(['user_id'=>$userId,'provider'=>$provider],['status'=>'disconnected']);
        DB::transaction(function () use ($connection,$state,$verifier) {
            $c=CalendarConnection::lockForUpdate()->findOrFail($connection->id);
            $c->forceFill(['state_hash'=>hash('sha256',$state),'code_verifier'=>$verifier,
                'state_expires_at'=>now()->addMinutes(10)])->save();
        });
        return $this->json(['state'=>$state,'authorize_url'=>$adapter->authorize($provider,$state,$verifier)]);
    }

    public function finish(Request $request,string $provider,CalendarProvider $adapter)
    {
        $userId=$this->userId($request);
        $this->validateProvider($provider);
        abort_unless(CalendarProvider::ready($provider),503,'This calendar provider is not configured.');
        $input=$request->validate(['state'=>['required','string','regex:/\A[0-9a-f]{64}\z/'],
            'code'=>['required','string','max:8192']]);
        // Connection row lock serializes account linking, sync, refresh and disconnect.
        // Consume the state even if the provider rejects the exchanged code.
        return DB::transaction(function () use ($input,$provider,$userId,$adapter) {
            $c=CalendarConnection::where('user_id',$userId)->where('provider',$provider)->lockForUpdate()->first();
            if (!$c || !$c->state_hash || !$c->state_expires_at?->isFuture() ||
                !hash_equals($c->state_hash,hash('sha256',$input['state']))) {
                return $this->json(['message'=>'Calendar connection request expired or already used.'],422);
            }
            $verifier=$c->code_verifier;
            $c->forceFill(['state_hash'=>null,'state_expires_at'=>null,'code_verifier'=>null])->save();
            try {
                [$tokens,$identity]=$adapter->exchange($provider,$input['code'],$verifier);
                // Never reuse event IDs or mappings against a different mailbox.
                if ($c->identity_hash && !hash_equals($c->identity_hash,$identity)) {
                    return $this->json(['message'=>'Reconnect the original calendar account. Switching accounts requires a reviewed reset.'],409);
                }
                $c->forceFill(['identity_hash'=>$identity,'status'=>'connected','last_error'=>null,
                    'next_sync_at'=>now()]);
                $adapter->storeTokens($c,$tokens);
                CalendarEventLink::where('calendar_connection_id',$c->id)->update(['retry_at'=>now()]);
                return $this->json(['status'=>'connected']);
            } catch (CalendarSyncException $e) {
                return $this->json(['message'=>'Calendar authorization failed. Restart connection and confirm consent.',
                    'reason'=>$e->reason],422);
            }
        });
    }

    public function disconnect(Request $request,string $provider)
    {
        $userId=$this->userId($request);
        $this->validateProvider($provider);
        DB::transaction(function () use ($userId,$provider) {
            $c=CalendarConnection::where('user_id',$userId)->where('provider',$provider)->lockForUpdate()->first();
            if ($c) {
                // Local opt-out is immediate and works even during provider outage.
                // Existing external events are intentionally left in the user's calendar.
                $c->forceFill(['status'=>'disconnected','access_token'=>null,'refresh_token'=>null,
                    'token_expires_at'=>null,'state_hash'=>null,'state_expires_at'=>null,'code_verifier'=>null,
                    'last_error'=>null,'next_sync_at'=>null])->save();
            }
        });
        return $this->json(['status'=>'disconnected']);
    }

    public function sync(Request $request,string $provider)
    {
        $userId=$this->userId($request);
        $this->validateProvider($provider);
        abort_unless(CalendarProvider::ready($provider),503);
        DB::transaction(function () use ($userId,$provider) {
            $c=CalendarConnection::where('user_id',$userId)->where('provider',$provider)->lockForUpdate()->firstOrFail();
            abort_unless($c->status==='connected',409,'Connect the calendar first.');
            // Request a cycle; respect provider retry backoff on individual links.
            if ($c->last_error!=='provider_rate_limited' && (!$c->last_sync_at || $c->last_sync_at->lt(now()->subMinute()))) {
                $c->forceFill(['next_sync_at'=>now()])->save();
            }
        });
        return $this->json(['status'=>'queued'],202);
    }
}
