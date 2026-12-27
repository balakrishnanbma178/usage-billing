<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Services\SubscriptionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $acme;

    private int $planId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-11 00:00:00');
        $this->acme = $this->merchant(timezone: 'UTC');
        $this->planId = $this->plan($this->acme, 'Growth', 3_000, 3_100, 1_000_000)->planId;
    }

    /** @param array<string, int> $usage units by date */
    private function customerWith(string $name, array $usage, string $since = '2026-10-01')
    {
        $customer = $this->customer($this->acme, $name);
        app(SubscriptionManager::class)->subscribe($this->acme, $customer->id, $this->planId, $this->date($since));

        foreach ($usage as $date => $units) {
            $this->usage($customer, $date, $units);
        }

        $this->rollUp($customer);

        return $customer;
    }

    private function dashboard()
    {
        return $this->getJson("/merchants/{$this->acme->id}/dashboard", $this->auth())->assertOk();
    }

    public function test_top_five_customers_this_month(): void
    {
        foreach ([10, 60, 30, 50, 20, 40] as $units) {
            $this->customerWith("Uses {$units}", ['2026-12-05' => $units, '2026-11-05' => 5_000]);
        }

        $this->assertSame([60, 50, 40, 30, 20], $this->dashboard()->json('top_customers.*.units'));
    }

    public function test_projected_overage_extends_the_run_rate_to_the_end_of_the_cycle(): void
    {
        // 2,000 units in exactly 10 of 31 days is heading for 6,200, against 3,100 included at 1.00 each.
        $this->customerWith('On course for overage', ['2026-12-04' => 2_000]);
        $this->customerWith('Within allowance', ['2026-12-04' => 500]);

        $this->dashboard()->assertJson([
            'projected_overage_revenue' => ['projected' => '3100.00', 'accrued' => '0.00'],
            'current_cycle' => ['units' => 2_500, 'allowance' => 6_200, 'active_subscriptions' => 2],
        ]);
    }

    public function test_a_finished_plan_segment_is_not_extrapolated(): void
    {
        $customer = $this->customerWith('Upgraded', ['2026-12-02' => 700]);
        $big = $this->plan($this->acme, 'Big', 9_000, 1_000_000, 1_000_000)->planId;
        app(SubscriptionManager::class)->changePlan($this->acme, $customer->id, $big, $this->date('2026-12-07'));

        // Six days on Growth include 600 units, so exactly 100 are over, now and at cycle end.
        $this->dashboard()->assertJson(['projected_overage_revenue' => ['projected' => '100.00', 'accrued' => '100.00']]);
    }

    public function test_churn_compares_the_same_days_and_needs_more_than_half(): void
    {
        $this->customerWith('Dropped', ['2026-11-05' => 100, '2026-12-05' => 49]);
        $this->customerWith('Exactly half', ['2026-11-05' => 100, '2026-12-05' => 50]);
        $this->customerWith('Stopped', ['2026-11-05' => 100]);
        // Only behind last month because this month is not over yet.
        $this->customerWith('Steady', ['2026-11-05' => 100, '2026-11-25' => 900, '2026-12-05' => 100]);
        $this->customerWith('New', ['2026-12-05' => 10], '2026-12-01');

        $churn = $this->dashboard()->json('churn_risk');

        $this->assertSame(['Stopped', 'Dropped'], array_column($churn['customers'], 'name'));
        $this->assertEquals([100, 51], array_column($churn['customers'], 'drop_percent'));
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-10'], $churn['compared']['current']);
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-10'], $churn['compared']['previous']);
    }

    public function test_churn_on_the_first_of_the_month_compares_the_last_two_full_months(): void
    {
        $this->travelTo('2026-12-01 10:00:00');
        $this->customerWith('Dropped', ['2026-10-31' => 100, '2026-11-30' => 10]);

        $this->assertSame(1, $this->dashboard()->json('churn_risk.total'));
    }

    public function test_the_dashboard_is_cached_for_a_short_time(): void
    {
        $customer = $this->customerWith('Buyer', ['2026-12-05' => 10]);
        $this->assertSame(10, $this->dashboard()->json('top_customers.0.units'));

        $this->usage($customer, '2026-12-06', 5);
        $this->rollUp($customer);
        DB::enableQueryLog();
        $this->assertSame(10, $this->dashboard()->json('top_customers.0.units'));
        $this->assertCount(0, DB::getQueryLog());

        $this->travel(31)->seconds();
        $this->assertSame(15, $this->dashboard()->json('top_customers.0.units'));
    }

    public function test_a_plan_change_shows_at_once(): void
    {
        $customer = $this->customerWith('Buyer', ['2026-12-05' => 10]);
        $this->assertSame('Growth', $this->dashboard()->json('active_plans.0.name'));

        $other = $this->plan($this->acme, 'Other', 100, 10, 0)->planId;
        $this->putJson("/customers/{$customer->id}/subscription", ['plan_id' => $other], $this->auth())->assertOk();

        $this->assertSame('Other', $this->dashboard()->json('active_plans.0.name'));
    }

    public function test_an_empty_merchant_works(): void
    {
        $this->dashboard()->assertJson(['top_customers' => [], 'churn_risk' => ['total' => 0]])->assertJsonCount(30, 'daily_usage');
    }

    public function test_tenants_are_isolated(): void
    {
        $this->merchant('other-key');
        $this->customerWith('Private', ['2026-12-05' => 10]);

        $this->getJson("/merchants/{$this->acme->id}/dashboard", $this->auth('other-key'))->assertNotFound();
        $this->getJson("/merchants/{$this->acme->id}/dashboard")->assertUnauthorized();
    }
}
