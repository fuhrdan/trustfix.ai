<?php

namespace App\Services;

use App\Models\CalendarConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

class CalendarProvider
{
    private const GOOGLE_SCOPE = 'https://www.googleapis.com/auth/calendar.events.owned';
    private const MS_SCOPE = 'https://graph.microsoft.com/Calendars.ReadWrite';
    private const MS_PROFILE = 'https://graph.microsoft.com/User.Read';
    // Stable application-specific named property, not an account identifier.
    private const MS_MARKER = 'String {cb9c7040-9ab7-49db-92eb-4b5461c5c3a8} Name TrustFixCalendarKey';

    public static function ready(string $provider): bool
    {
        if (!in_array($provider,['google','microsoft'],true) || !config('calendar_sync.enabled')) {
            return false;
        }
        $settings = config('calendar_sync.providers.'.$provider);
        $redirect = (string)config('calendar_sync.redirect_uri');
        $frontend = rtrim((string)config('trustfix.frontend_url'),'/');
        return !empty($settings['enabled']) && !empty($settings['client_id']) && !empty($settings['client_secret']) &&
            str_starts_with($frontend,'https://') && $redirect === $frontend.'/calendar_connections.php' &&
            filter_var($redirect,FILTER_VALIDATE_URL) !== false;
    }

    private function scopes(string $provider): string
    {
        return $provider==='google' ? 'openid '.self::GOOGLE_SCOPE : 'offline_access '.self::MS_SCOPE.' '.self::MS_PROFILE;
    }

    public function authorize(string $provider,string $state,string $verifier): string
    {
        $this->check($provider);
        $query = [
            'client_id'=>config('calendar_sync.providers.'.$provider.'.client_id'),
            'response_type'=>'code',
            'redirect_uri'=>config('calendar_sync.redirect_uri'),
            'scope'=>$this->scopes($provider),'state'=>$state,
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),
            'code_challenge_method'=>'S256',
        ];
        if ($provider==='google') {
            $url='https://accounts.google.com/o/oauth2/v2/auth';
            $query += ['access_type'=>'offline','prompt'=>'consent select_account'];
        } else {
            $url='https://login.microsoftonline.com/common/oauth2/v2.0/authorize';
            $query += ['response_mode'=>'query','prompt'=>'select_account'];
        }
        return $url.'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }

    private function check(string $provider): void
    {
        if (!self::ready($provider)) {
            throw new CalendarSyncException('provider_disabled',false,900);
        }
    }

    private function http()
    {
        // Never follow a redirect containing access tokens or client credentials.
        return Http::acceptJson()->connectTimeout(5)->timeout(12)->withOptions(['allow_redirects'=>false]);
    }

    private function tokenRequest(string $provider,array $fields): array
    {
        $this->check($provider);
        $url=$provider==='google'?'https://oauth2.googleapis.com/token':
            'https://login.microsoftonline.com/common/oauth2/v2.0/token';
        try {
            $r=$this->http()->asForm()->post($url,$fields+[
                'client_id'=>config('calendar_sync.providers.'.$provider.'.client_id'),
                'client_secret'=>config('calendar_sync.providers.'.$provider.'.client_secret'),
            ]);
        } catch (ConnectionException $e) {
            throw new CalendarSyncException('provider_unavailable');
        }
        if (!$r->successful()) {
            if (in_array($r->json('error'),['invalid_grant','interaction_required','consent_required','invalid_client'],true)) {
                throw new CalendarSyncException('authorization_required',true);
            }
            $this->checkResponse($r);
        }
        $data=$r->json();
        if (!is_array($data) || !is_string($data['access_token']??null) || strlen($data['access_token'])>32768 ||
            $data['access_token']==='' || strtolower((string)($data['token_type']??''))!=='bearer' ||
            !is_numeric($data['expires_in']??null) || (int)$data['expires_in']<=0 ||
            (isset($data['refresh_token']) && (!is_string($data['refresh_token']) || strlen($data['refresh_token'])>32768))) {
            throw new CalendarSyncException('invalid_token_response',true);
        }
        if (isset($data['scope'])) {
            $scopes=preg_split('/\s+/',strtolower((string)$data['scope']),-1,PREG_SPLIT_NO_EMPTY);
            $needed=$provider==='google'?[strtolower(self::GOOGLE_SCOPE)]:['calendars.readwrite','user.read'];
            $scopes=array_map(fn($s)=>str_replace('https://graph.microsoft.com/','',$s),$scopes);
            if (array_diff($needed,$scopes)) {
                throw new CalendarSyncException('calendar_permission_required',true);
            }
        }
        return $data;
    }

    public function exchange(string $provider,string $code,string $verifier): array
    {
        $tokens=$this->tokenRequest($provider,[
            'grant_type'=>'authorization_code','code'=>$code,'code_verifier'=>$verifier,
            'redirect_uri'=>config('calendar_sync.redirect_uri'),
        ]);
        if (empty($tokens['refresh_token'])) {
            throw new CalendarSyncException('offline_permission_required',true);
        }
        // Retrieve a stable account identifier over the authenticated provider API.
        // Do not accept identity from browser input or unverified ID token claims.
        $response=$this->resource($provider,$tokens['access_token'],'GET',
            $provider==='google'?'https://openidconnect.googleapis.com/v1/userinfo':
                'https://graph.microsoft.com/v1.0/me?$select=id');
        $id=$response->json($provider==='google'?'sub':'id');
        if (!is_string($id) || $id==='' || strlen($id)>512) {
            throw new CalendarSyncException('provider_identity_unavailable',true);
        }
        return [$tokens,hash('sha256',$provider.':'.$id)];
    }

    public function storeTokens(CalendarConnection $connection,array $tokens): void
    {
        $connection->access_token=$tokens['access_token'];
        if (!empty($tokens['refresh_token'])) {
            $connection->refresh_token=$tokens['refresh_token'];
        }
        $connection->token_expires_at=now()->addSeconds(min(86400,max(1,(int)$tokens['expires_in'])));
        $connection->save();
    }

    // Caller serializes refresh and sync using a locked connection row.
    public function access(CalendarConnection $connection): string
    {
        if ($connection->access_token && $connection->token_expires_at?->gt(now()->addMinutes(2))) {
            return $connection->access_token;
        }
        if (!$connection->refresh_token) {
            throw new CalendarSyncException('authorization_required',true);
        }
        $data=$this->tokenRequest($connection->provider,[
            'grant_type'=>'refresh_token','refresh_token'=>$connection->refresh_token,
        ]);
        $this->storeTokens($connection,$data);
        return $connection->access_token;
    }

    private function checkResponse(Response $response): void
    {
        if ($response->successful()) { return; }
        if ($response->status()===401) { throw new CalendarSyncException('authorization_required',true); }
        if ($response->status()===403 && in_array($response->json('error.errors.0.reason'),['insufficientPermissions','authError'],true)) {
            throw new CalendarSyncException('calendar_permission_required',true);
        }
        if ($response->status()===429) {
            throw new CalendarSyncException('provider_rate_limited',false,
                min(86400,max(300,(int)$response->header('Retry-After'))));
        }
        if ($response->serverError()) { throw new CalendarSyncException('provider_unavailable'); }
        if (in_array($response->status(),[409,412],true)) { throw new CalendarSyncException('provider_conflict'); }
        throw new CalendarSyncException('provider_rejected_request',false,1800);
    }

    private function resource(string $provider,string $token,string $method,string $url,?array $body=null,bool $allowMissing=false,?string $etag=null): Response
    {
        $this->check($provider);
        $http=$this->http()->withToken($token);
        if ($provider==='microsoft') { $http=$http->withHeaders(['Prefer'=>'IdType="ImmutableId", outlook.timezone="UTC"']); }
        if ($etag) { $http=$http->withHeaders(['If-Match'=>$etag]); }
        try {
            $r=$http->send($method,$url,$body===null?[]:['json'=>$body]);
        } catch (ConnectionException $e) {
            throw new CalendarSyncException('provider_unavailable');
        }
        if ($allowMissing && in_array($r->status(),[404,410],true)) { return $r; }
        $this->checkResponse($r);
        return $r;
    }

    private function googleUrl(string $key): string
    {
        // Google event IDs use the base32hex alphabet. Our random hex key fits.
        return 'https://www.googleapis.com/calendar/v3/calendars/primary/events/tf'.$key;
    }

    private function graphUrl(string $id=''): string
    {
        return 'https://graph.microsoft.com/v1.0/me/events'.($id!==''?'/'.rawurlencode($id):'');
    }

    private function graphQuery(string $key,bool $search): string
    {
        $marker="id eq '".self::MS_MARKER."'";
        // Use a fixed marker and locally generated hex key, never a browser filter.
        $query=['$select'=>'id,attendees,recurrence','$expand'=>"singleValueExtendedProperties(\$filter=$marker)"];
        if ($search) {
            $query['$filter']="singleValueExtendedProperties/Any(ep: ep/id eq '".self::MS_MARKER."' and ep/value eq '$key')";
            $query['$top']=2;
        }
        return '?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    }

    // Only retrieve events bearing this link's unguessable TrustFix marker.
    // Never read a full calendar, and never mutate an unrelated event.
    public function lookup(string $provider,string $token,string $key,?string $remoteId): ?array
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/',$key)) { throw new CalendarSyncException('invalid_event_key'); }
        if ($provider==='google') {
            $r=$this->resource($provider,$token,'GET',$this->googleUrl($key).'?fields=id,status,extendedProperties,attendees,recurrence,etag',null,true);
            if (in_array($r->status(),[404,410],true) || $r->json('status')==='cancelled') { return null; }
            $event=$r->json();
            if (($event['id']??null)!=='tf'.$key ||
                ($event['extendedProperties']['private']['trustfixKey']??null)!==$key) {
                throw new CalendarSyncException('event_ownership_conflict',false,86400);
            }
        } else {
            // Search by private named property when the POST response was lost or
            // the local mapping has no ID; never follow arbitrary nextLink URLs.
            if ($remoteId) {
                $r=$this->resource($provider,$token,'GET',$this->graphUrl($remoteId).$this->graphQuery($key,false),null,true);
                if ($r->status()!==404 && $r->status()!==410) { $event=$r->json(); }
            }
            if (!isset($event)) {
                $r=$this->resource($provider,$token,'GET',$this->graphUrl().$this->graphQuery($key,true));
                $rows=$r->json('value');
                if (!is_array($rows) || count($rows)>1 || $r->json('@odata.nextLink')) {
                    throw new CalendarSyncException('event_ownership_conflict',false,86400);
                }
                if (!$rows) { return null; }
                $event=$rows[0];
            }
            $owned=false;
            foreach (($event['singleValueExtendedProperties']??[]) as $property) {
                if (is_string($property['id']??null) && strcasecmp($property['id'],self::MS_MARKER)===0 && ($property['value']??null)===$key) { $owned=true; }
            }
            if (!$owned || !is_string($event['id']??null) || $event['id']==='') {
                throw new CalendarSyncException('event_ownership_conflict',false,86400);
            }
        }
        // Do not modify user-converted meetings or recurring events.
        if (!empty($event['attendees']) || !empty($event['recurrence'])) {
            throw new CalendarSyncException('event_has_attendees_or_recurrence',false,86400);
        }
        return ['id'=>$event['id'],'etag'=>$event['etag']??$event['@odata.etag']??null];
    }

    private function body(string $provider,array $visit): array
    {
        // No address, customer name, contractor name, phone, price or description.
        if ($provider==='google') {
            return ['summary'=>'TrustFix repair visit','description'=>$visit['url'],
                'start'=>['dateTime'=>$visit['start'].'Z','timeZone'=>'UTC'],
                'end'=>['dateTime'=>$visit['end'].'Z','timeZone'=>'UTC'],
                'visibility'=>'private','transparency'=>'opaque'];
        }
        return ['subject'=>'TrustFix repair visit','body'=>['contentType'=>'text','content'=>$visit['url']],
            'start'=>['dateTime'=>$visit['start'],'timeZone'=>'UTC'],
            'end'=>['dateTime'=>$visit['end'],'timeZone'=>'UTC'],
            'sensitivity'=>'private','showAs'=>'busy'];
    }

    public function create(string $provider,string $token,string $key,array $visit): string
    {
        $body=$this->body($provider,$visit);
        if ($provider==='google') {
            $url='https://www.googleapis.com/calendar/v3/calendars/primary/events?sendUpdates=none';
            $body+=['id'=>'tf'.$key,'extendedProperties'=>['private'=>['trustfixKey'=>$key]]];
        } else {
            $url='https://graph.microsoft.com/v1.0/me/calendar/events';
            $transaction=substr($key,0,8).'-'.substr($key,8,4).'-'.substr($key,12,4).'-'.substr($key,16,4).'-'.substr($key,20);
            $body+=['transactionId'=>$transaction,'singleValueExtendedProperties'=>[['id'=>self::MS_MARKER,'value'=>$key]]];
        }
        $response=$this->resource($provider,$token,'POST',$url,$body);
        $id=$response->json('id');
        if (!is_string($id) || $id==='' || strlen($id)>4096 || ($provider==='google' && $id!=='tf'.$key)) {
            throw new CalendarSyncException('unknown_create_result');
        }
        return $id;
    }

    public function update(string $provider,string $token,string $key,array $remote,array $visit): void
    {
        $url=$provider==='google'?$this->googleUrl($key).'?sendUpdates=none':$this->graphUrl($remote['id']);
        $this->resource($provider,$token,'PATCH',$url,$this->body($provider,$visit),false,$remote['etag']);
    }

    public function delete(string $provider,string $token,string $key,array $remote): void
    {
        $url=$provider==='google'?$this->googleUrl($key).'?sendUpdates=none':$this->graphUrl($remote['id']);
        $this->resource($provider,$token,'DELETE',$url,null,true,$remote['etag']);
    }
}
