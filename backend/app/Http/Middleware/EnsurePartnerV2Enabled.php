<?php

namespace App\Http\Middleware;

use App\Models\PartnerApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePartnerV2Enabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('partner_api.v2_enabled')) {
            return response()->json(['message'=>'Partner API v2 is not enabled.'],503);
        }
        $client = $request->attributes->get('partner_client');
        if (!$client instanceof PartnerApiClient || !array_intersect(
            (array)$client->scopes, ['integration:read','integration:write','integration:appointments:read','integration:appointments:request']
        )) {
            return response()->json(['message'=>'A v2 integration permission is required.'],403);
        }
        foreach ((array)$client->scopes as $scope) {
            if (!is_string($scope) || !str_starts_with($scope,'integration:')) {
                return response()->json(['message'=>'Use a dedicated v2 credential.'],403);
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }
}
