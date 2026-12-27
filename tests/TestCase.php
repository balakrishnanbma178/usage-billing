<?php

namespace Tests;

use App\Enums\BillingCycle;
use App\Models\Customer;
use App\Models\Merchant;
use App\Services\PlanCatalog;
use App\Services\UsageAggregator;
use App\Support\PlanTerms;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC');
    }

    protected function merchant(string $key = 'test-key', string $timezone = 'Asia/Kolkata'): Merchant
    {
        return Merchant::create(['name' => "Merchant {$key}", 'timezone' => $timezone, 'api_key_hash' => Merchant::hashKey($key)]);
    }

    protected function customer(Merchant $merchant, string $name = 'Customer'): Customer
    {
        return $merchant->customers()->create(['name' => $name]);
    }

    /** Price in rupees and rate in rupees per unit x 1,000,000. */
    protected function plan(Merchant $merchant, string $name, int $price, int $included, int $rateMicros, BillingCycle $cycle = BillingCycle::Monthly): PlanTerms
    {
        return app(PlanCatalog::class)->create($merchant->id, $name, $cycle, $price * 100, $included, $rateMicros);
    }

    protected function usage(Customer $customer, string $date, int $units): void
    {
        DB::table('usage_events')->insert([
            'merchant_id' => $customer->merchant_id,
            'customer_id' => $customer->id,
            'idempotency_key' => (string) Str::uuid(),
            'units' => $units,
            'usage_date' => $date,
            'occurred_at' => "{$date} 06:00:00",
            'created_at' => now()->toDateTimeString(),
        ]);
    }

    protected function rollUp(Customer $customer, string $from = '2026-01-01', string $to = '2028-01-01'): void
    {
        app(UsageAggregator::class)->aggregate($customer->merchant_id, [$customer->id], $this->date($from), $this->date($to));
    }

    /** @return array<string, string> */
    protected function auth(string $key = 'test-key'): array
    {
        return ['Authorization' => "Bearer {$key}"];
    }
}
