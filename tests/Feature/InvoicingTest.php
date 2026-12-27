<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Exceptions\BusinessRuleException;
use App\Jobs\GenerateInvoice;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Services\InvoiceGenerator;
use App\Services\PlanCatalog;
use App\Services\SubscriptionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InvoicingTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $acme;

    private Customer $buyer;

    private SubscriptionManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->acme = $this->merchant();
        $this->buyer = $this->customer($this->acme);
        $this->manager = app(SubscriptionManager::class);
    }

    private function subscribe(int $planId, string $on): Subscription
    {
        return $this->manager->subscribe($this->acme, $this->buyer->id, $planId, $this->date($on));
    }

    private function change(int $planId, string $on): Subscription
    {
        return $this->manager->changePlan($this->acme, $this->buyer->id, $planId, $this->date($on));
    }

    private function closeCycles(string $nowUtc): void
    {
        $this->travelTo($nowUtc);
        $this->artisan('billing:close-cycles')->assertSuccessful();
    }

    public function test_full_cycle_with_overage(): void
    {
        $plan = $this->plan($this->acme, 'Growth', 3_000, 1_000, 500_000);
        $this->subscribe($plan->planId, '2026-11-01');
        $this->usage($this->buyer, '2026-11-01', 700);
        $this->usage($this->buyer, '2026-11-30', 500);
        $this->usage($this->buyer, '2026-12-01', 9_999); // next cycle

        $this->closeCycles('2026-12-02 12:00:00');

        $invoice = Invoice::sole();
        $this->assertSame([300_000, 10_000, 310_000], [$invoice->base_minor, $invoice->overage_minor, $invoice->total_minor]);
        $this->assertSame(1_200, $invoice->lines->sole()->units_used);
        $this->assertSame('2026-12-01', Subscription::sole()->unbilled_from->toDateString());
    }

    public function test_first_invoice_is_prorated_and_the_next_is_not(): void
    {
        $plan = $this->plan($this->acme, 'Growth', 3_000, 1_000, 500_000);
        $this->subscribe($plan->planId, '2026-11-16'); // 15 of 30 days
        $this->usage($this->buyer, '2026-11-20', 600); // allowance is 500

        $this->closeCycles('2027-01-02 12:00:00');

        [$first, $second] = Invoice::orderBy('period_start')->get()->all();
        $this->assertSame([150_000, 5_000], [$first->base_minor, $first->overage_minor]);
        $this->assertSame([300_000, 0], [$second->base_minor, $second->overage_minor]);
    }

    public function test_nothing_is_billed_until_the_late_window_has_closed(): void
    {
        $plan = $this->plan($this->acme, 'Growth', 3_000, 1_000, 500_000);
        $this->subscribe($plan->planId, '2026-11-01');

        // November ends in Kolkata at 18:30 UTC on the 30th; 25 hours later is 19:30 UTC on 1 December.
        $this->closeCycles('2026-12-01 19:29:59');
        $this->assertDatabaseCount('invoices', 0);

        $this->closeCycles('2026-12-01 19:30:00');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_a_repeated_job_does_not_bill_twice(): void
    {
        $plan = $this->plan($this->acme, 'Growth', 3_000, 1_000, 500_000);
        $subscription = $this->subscribe($plan->planId, '2026-11-01');
        $this->travelTo('2026-12-02 12:00:00');

        $job = new GenerateInvoice($subscription->id, '2026-11-01');
        $job->handle(app(InvoiceGenerator::class));
        $job->handle(app(InvoiceGenerator::class));

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_one_job_is_queued_per_due_subscription(): void
    {
        Queue::fake();
        $plan = $this->plan($this->acme, 'Growth', 3_000, 1_000, 500_000);
        $this->subscribe($plan->planId, '2026-11-01');
        $this->manager->subscribe($this->acme, $this->customer($this->acme)->id, $plan->planId, $this->date('2026-12-01'));

        $this->closeCycles('2026-12-02 12:00:00');

        Queue::assertPushed(GenerateInvoice::class, 1);
    }

    public function test_mid_cycle_plan_change_charges_each_plan_for_its_own_days(): void
    {
        $small = $this->plan($this->acme, 'Small', 900, 300, 1_000_000);
        $large = $this->plan($this->acme, 'Large', 3_000, 3_000, 500_000);
        $this->subscribe($small->planId, '2026-11-01');
        $this->change($large->planId, '2026-11-11'); // 10 days small, 20 days large
        $this->usage($this->buyer, '2026-11-10', 150);   // small allows 100: 50 over at 1.00
        $this->usage($this->buyer, '2026-11-11', 2_100); // large allows 2,000: 100 over at 0.50

        $this->closeCycles('2026-12-02 12:00:00');

        $lines = Invoice::sole()->lines;
        $this->assertSame([30_000, 100, 5_000], [$lines[0]->base_minor, $lines[0]->units_allowed, $lines[0]->overage_minor]);
        $this->assertSame([200_000, 2_000, 5_000], [$lines[1]->base_minor, $lines[1]->units_allowed, $lines[1]->overage_minor]);
        $this->assertSame(240_000, Invoice::sole()->total_minor);
    }

    public function test_several_changes_on_one_day_keep_only_the_last(): void
    {
        [$a, $b, $c] = array_map(fn ($n) => $this->plan($this->acme, $n, 300, 100, 0)->planId, ['A', 'B', 'C']);
        $this->subscribe($a, '2026-11-01');
        $this->change($b, '2026-11-16');
        $subscription = $this->change($c, '2026-11-16');

        $this->assertSame(['2026-11-01', '2026-11-16'], $subscription->segments()->get()->map(fn ($s) => $s->starts_on->toDateString())->all());

        // And back to the original on the same day leaves no trace.
        $this->change($a, '2026-11-16');
        $this->assertSame(1, $subscription->segments()->count());
        $this->assertNull($subscription->segments()->sole()->ends_on);
    }

    public function test_change_on_the_first_day_replaces_the_plan(): void
    {
        $a = $this->plan($this->acme, 'A', 300, 100, 0)->planId;
        $b = $this->plan($this->acme, 'B', 600, 100, 0)->planId;
        $this->subscribe($a, '2026-11-01');
        $this->change($b, '2026-11-01');

        $this->closeCycles('2026-12-02 12:00:00');

        $this->assertSame(60_000, Invoice::sole()->total_minor);
    }

    public function test_monthly_to_yearly_bills_the_month_early_and_starts_a_prorated_year(): void
    {
        $monthly = $this->plan($this->acme, 'Monthly', 300, 100, 0)->planId;
        $yearly = $this->plan($this->acme, 'Yearly', 3_650, 100, 0, BillingCycle::Yearly)->planId;
        $this->subscribe($monthly, '2027-06-01');
        $new = $this->change($yearly, '2027-06-16');

        $this->closeCycles('2027-06-17 12:00:00');
        $this->assertSame(15_000, Invoice::sole()->total_minor); // 15 of 30 days
        $this->assertSame(1, Subscription::whereNotNull('active_customer_id')->count());

        $this->closeCycles('2028-01-02 12:00:00');
        // 16 June to 31 December is 199 of 365 days.
        $this->assertSame(199_000, Invoice::where('subscription_id', $new->id)->sole()->total_minor);
        $this->assertDatabaseCount('invoices', 2);
    }

    public function test_change_of_cycle_on_the_first_day_leaves_nothing_to_bill_on_the_old_one(): void
    {
        $monthly = $this->plan($this->acme, 'Monthly', 300, 100, 0)->planId;
        $yearly = $this->plan($this->acme, 'Yearly', 3_650, 100, 0, BillingCycle::Yearly)->planId;
        $this->subscribe($monthly, '2027-06-01');
        $this->change($yearly, '2027-06-01');

        $this->assertSame('yearly', Subscription::sole()->billing_cycle->value);
    }

    public function test_a_change_cannot_reach_into_an_invoiced_period(): void
    {
        $a = $this->plan($this->acme, 'A', 300, 100, 0)->planId;
        $b = $this->plan($this->acme, 'B', 600, 100, 0)->planId;
        $this->subscribe($a, '2026-11-01');
        $this->closeCycles('2026-12-02 12:00:00');

        $this->expectException(BusinessRuleException::class);
        $this->change($b, '2026-11-20');
    }

    public function test_change_after_cycle_end_but_before_invoicing_does_not_alter_the_old_cycle(): void
    {
        $a = $this->plan($this->acme, 'A', 300, 100, 0)->planId;
        $b = $this->plan($this->acme, 'B', 600, 100, 0)->planId;
        $this->subscribe($a, '2026-11-01');
        $this->change($b, '2026-12-01');

        $this->closeCycles('2026-12-02 12:00:00');

        $this->assertSame(30_000, Invoice::sole()->total_minor);
    }

    public function test_repricing_leaves_existing_subscribers_on_their_price(): void
    {
        $plan = $this->plan($this->acme, 'A', 300, 100, 0)->planId;
        $this->subscribe($plan, '2026-11-01');
        app(PlanCatalog::class)->reprice($this->acme->id, $plan, 99_900, 100, 0);
        $newcomer = $this->customer($this->acme);
        $this->manager->subscribe($this->acme, $newcomer->id, $plan, $this->date('2026-11-01'));

        $this->closeCycles('2026-12-02 12:00:00');

        $this->assertSame(30_000, $this->buyer->invoices()->sole()->total_minor);
        $this->assertSame(99_900, $newcomer->invoices()->sole()->total_minor);
    }

    public function test_the_demo_clock_is_refused_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('billing:close-cycles', ['--as-of' => '2030-01-01'])->assertFailed();
    }
}
