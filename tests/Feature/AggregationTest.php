<?php

namespace Tests\Feature;

use App\Jobs\AggregateDailyUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AggregationTest extends TestCase
{
    use RefreshDatabase;

    public function test_totals_are_per_customer_and_day(): void
    {
        $merchant = $this->merchant();
        [$a, $b] = [$this->customer($merchant), $this->customer($merchant)];
        $this->usage($a, '2026-12-01', 10);
        $this->usage($a, '2026-12-01', 15);
        $this->usage($a, '2026-12-02', 7);
        $this->usage($b, '2026-12-01', 100);

        $this->rollUp($a);
        $this->rollUp($b);

        $this->assertDatabaseCount('daily_usages', 3);
        $this->assertDatabaseHas('daily_usages', ['customer_id' => $a->id, 'usage_date' => '2026-12-01', 'units' => 25, 'events_count' => 2]);
        $this->assertDatabaseHas('daily_usages', ['customer_id' => $b->id, 'usage_date' => '2026-12-01', 'units' => 100]);
    }

    public function test_running_twice_does_not_double_count_and_picks_up_new_events(): void
    {
        $customer = $this->customer($this->merchant());
        $this->usage($customer, '2026-12-01', 10);
        $this->rollUp($customer);
        $this->rollUp($customer);
        $this->assertSame(10, (int) DB::table('daily_usages')->sum('units'));

        $this->usage($customer, '2026-12-01', 5);
        $this->rollUp($customer);
        $this->assertSame(15, (int) DB::table('daily_usages')->sum('units'));
    }

    public function test_the_end_date_is_exclusive(): void
    {
        $customer = $this->customer($this->merchant());
        $this->usage($customer, '2026-12-01', 1);
        $this->usage($customer, '2026-12-02', 1);

        $this->rollUp($customer, '2026-12-01', '2026-12-02');

        $this->assertDatabaseCount('daily_usages', 1);
    }

    public function test_the_command_queues_one_job_per_chunk_of_customers(): void
    {
        Queue::fake();
        config(['billing.aggregation.customers_per_job' => 2]);
        $merchant = $this->merchant();
        collect(range(1, 5))->each(fn () => $this->customer($merchant));

        $this->artisan('usage:aggregate')->assertSuccessful();

        Queue::assertPushed(AggregateDailyUsage::class, 3);
    }
}
