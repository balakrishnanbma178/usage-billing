<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Merchant;
use App\Support\MerchantContext;
use Illuminate\Support\Facades\Cache;

/**
 * Cached lookups for the usage endpoint, so a warm request costs one INSERT and no SELECT.
 * Unknown keys and customers are not cached, so a newly created one works at once.
 */
class TenantLookup
{
    public function byApiKey(string $apiKey): ?MerchantContext
    {
        $hash = Merchant::hashKey($apiKey);

        $data = Cache::remember("merchant_key:{$hash}", config('billing.cache_ttl_seconds'), function () use ($hash) {
            $merchant = Merchant::where('api_key_hash', $hash)->first();

            return $merchant ? get_object_vars($merchant->context()) : null;
        });

        return $data ? new MerchantContext(...$data) : null;
    }

    public function ownsCustomer(int $merchantId, int $customerId): bool
    {
        return (bool) Cache::remember(
            "merchant:{$merchantId}:customer:{$customerId}",
            config('billing.cache_ttl_seconds'),
            fn () => Customer::whereKey($customerId)->where('merchant_id', $merchantId)->exists() ?: null,
        );
    }
}
