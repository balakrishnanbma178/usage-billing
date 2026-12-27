<?php

namespace App\Http\Middleware;

use App\Services\TenantLookup;
use App\Support\MerchantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMerchant
{
    public function __construct(private TenantLookup $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $apiKey = $request->bearerToken();
        $merchant = $apiKey ? $this->tenants->byApiKey($apiKey) : null;

        if (! $merchant) {
            return response()->json(['error' => 'unauthenticated', 'message' => 'Send a valid API key as a Bearer token.'], 401);
        }

        // 404, not 403, so a key cannot be used to find out which merchant ids exist.
        $routeId = $request->route('merchantId');
        abort_if($routeId !== null && (int) $routeId !== $merchant->id, 404, 'Not found.');

        $request->attributes->set(MerchantContext::class, $merchant);

        return $next($request);
    }
}
