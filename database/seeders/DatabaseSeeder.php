<?php

namespace Database\Seeders;

use App\Enums\BillingCycle;
use App\Models\Merchant;
use App\Services\MerchantDashboard;
use App\Services\PlanCatalog;
use App\Services\SubscriptionManager;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Demo data relative to today: two past months are invoiced and the current one is in progress. */
class DatabaseSeeder extends Seeder
{
    public const ACME_KEY = 'demo-acme-key';

    public const GLOBEX_KEY = 'demo-globex-key';

    public function run(PlanCatalog $plans, SubscriptionManager $subscriptions): void
    {
        mt_srand(20261222);
        Cache::flush(); // ids restart after migrate:fresh, so cached plans would describe the old data

        $acme = Merchant::create(['name' => 'Acme Corp', 'api_key_hash' => Merchant::hashKey(self::ACME_KEY)]);
        $today = $acme->context()->today();
        $start = $today->startOfMonth()->subMonths(2);
        $dropFrom = MerchantDashboard::churnWindows($today)['current'][0];

        $plan = fn (string $name, BillingCycle $cycle, int $price, int $included, int $micros) => $plans
            ->create($acme->id, $name, $cycle, $price * 100, $included, $micros)->planId;

        $starter = $plan('Starter', BillingCycle::Monthly, 999, 10_000, 120_000);
        $growth = $plan('Growth', BillingCycle::Monthly, 4_999, 40_000, 85_000);
        $scale = $plan('Scale', BillingCycle::Monthly, 14_999, 150_000, 52_500);
        $annual = $plan('Growth Annual', BillingCycle::Yearly, 49_990, 480_000, 80_000);

        // name, plan, start, average units per day, change to plan
        $customers = [
            ['Beta Retail Pvt Ltd', $growth, $start, 1_900, null],
            ['Craft Foods Co.', $growth, $start, 1_450, null],
            ['Delta Mart', $growth, $start, 1_250, null],
            ['Evergreen Logistics', $scale, $start, 5_200, null],
            ['Falcon Travels', $starter, $start, 410, null],
            ['Harbour Books', $starter, $start, 120, null],
            ['Indigo Clinics', $annual, $start, 1_500, null],
            ['Juniper Labs', $starter, $start->addDays(16), 380, null],    // joined mid-cycle
            ['Kaveri Textiles', $starter, $start, 900, $growth],           // upgraded mid-cycle
            ['Nova Traders', $growth, $start, 1_100, null],                // churn risk
            ['QuickMart', $starter, $start, 300, null],                    // churn risk
        ];
        $falling = ['Nova Traders' => 0.38, 'QuickMart' => 0.45];

        foreach ($customers as [$name, $planId, $from, $daily, $changeTo]) {
            $customer = $acme->customers()->create(['name' => $name]);
            $subscriptions->subscribe($acme, $customer->id, $planId, $from);

            if ($changeTo) {
                $subscriptions->changePlan($acme, $customer->id, $changeTo, $start->addMonth()->addDays(14));
            }

            for ($date = $from; $date->lte($today); $date = $date->addDay()) {
                $factor = isset($falling[$name]) && $date->gte($dropFrom) ? $falling[$name] : 1;
                $this->events($acme->id, $customer->id, $date->toDateString(), (int) ($daily * $factor));
            }
        }

        $globex = Merchant::create(['name' => 'Globex', 'api_key_hash' => Merchant::hashKey(self::GLOBEX_KEY)]);
        $basic = $plans->create($globex->id, 'Basic', BillingCycle::Monthly, 49_900, 5_000, 100_000)->planId;
        $customer = $globex->customers()->create(['name' => 'Initech']);
        $subscriptions->subscribe($globex, $customer->id, $basic, $start);
        $this->events($globex->id, $customer->id, $today->toDateString(), 700);

        Artisan::call('usage:aggregate', ['--days' => 100, '--sync' => true]);
        Artisan::call('billing:close-cycles', ['--sync' => true]);

        $this->command?->info("Acme Corp: merchant {$acme->id}, API key ".self::ACME_KEY);
        $this->command?->info("Globex:    merchant {$globex->id}, API key ".self::GLOBEX_KEY);
    }

    private function events(int $merchantId, int $customerId, string $date, int $average): void
    {
        $rows = [];

        foreach (range(1, 6) as $n) {
            $rows[] = [
                'merchant_id' => $merchantId,
                'customer_id' => $customerId,
                'idempotency_key' => "seed-{$customerId}-{$date}-{$n}",
                'units' => max(1, (int) ($average / 6 * mt_rand(80, 120) / 100)),
                'usage_date' => $date,
                'occurred_at' => "{$date} 00:0{$n}:00",
                'created_at' => now()->toDateTimeString(),
            ];
        }

        DB::table('usage_events')->insert($rows);
    }
}
