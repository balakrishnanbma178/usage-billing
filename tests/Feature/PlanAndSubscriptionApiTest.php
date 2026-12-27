<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Services\PlanCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlanAndSubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->acme = $this->merchant();
    }

    public function test_plan_lookups_are_cached_and_a_new_price_shows_at_once(): void
    {
        $plan = $this->plan($this->acme, 'Growth', 100, 10, 0);
        $this->getJson('/plans', $this->auth())->assertJsonPath('data.0.base_price', '100.00');

        DB::enableQueryLog();
        $this->getJson('/plans', $this->auth());
        $this->assertCount(0, DB::getQueryLog());

        $this->putJson("/plans/{$plan->planId}/pricing", ['base_price' => 150, 'included_units' => 10, 'overage_rate' => '0.0025'], $this->auth())
            ->assertOk()->assertJson(['base_price' => '150.00', 'overage_rate' => '0.002500']);
        $this->getJson('/plans', $this->auth())->assertJsonPath('data.0.base_price', '150.00');
    }

    public function test_version_terms_are_loaded_once(): void
    {
        $terms = $this->plan($this->acme, 'Growth', 100, 10, 0);
        $catalog = app(PlanCatalog::class);
        $this->assertEquals([$terms->versionId => $terms], $catalog->terms([$terms->versionId]));

        DB::enableQueryLog();
        $catalog->terms([$terms->versionId]);
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_subscribe_change_and_read_over_http(): void
    {
        $a = $this->plan($this->acme, 'A', 100, 10, 0)->planId;
        $b = $this->plan($this->acme, 'B', 200, 20, 0)->planId;
        $id = $this->postJson('/customers', ['name' => 'Buyer'], $this->auth())->assertCreated()->json('id');

        $this->travelTo('2026-12-10 12:00:00');
        $this->putJson("/customers/{$id}/subscription", ['plan_id' => $a], $this->auth())->assertConflict();
        $this->postJson("/customers/{$id}/subscription", ['plan_id' => $a], $this->auth())->assertCreated();
        $this->postJson("/customers/{$id}/subscription", ['plan_id' => $a], $this->auth())->assertConflict();

        $this->travelTo('2026-12-20 12:00:00');
        $this->putJson("/customers/{$id}/subscription", ['plan_id' => $b], $this->auth())->assertOk()
            ->assertJsonPath('plan_history.0.to', '2026-12-19')
            ->assertJsonPath('plan_history.1.from', '2026-12-20');

        $this->travelTo('2027-01-03 00:00:00');
        $this->artisan('billing:close-cycles');
        $this->getJson("/customers/{$id}/invoices", $this->auth())->assertOk()
            ->assertJsonPath('data.0.period', ['from' => '2026-12-10', 'to' => '2026-12-31'])
            ->assertJsonPath('data.0.lines.0.prorated_days', '10/31')
            ->assertJsonPath('data.0.total', '109.68'); // 32.26 + 77.42
    }

    public function test_another_merchants_records_are_not_reachable(): void
    {
        $this->merchant('other-key');
        $plan = $this->plan($this->acme, 'A', 100, 10, 0)->planId;
        $customer = $this->customer($this->acme);
        $pricing = ['base_price' => 1, 'included_units' => 1, 'overage_rate' => 1];

        $this->putJson("/plans/{$plan}/pricing", $pricing, $this->auth('other-key'))->assertNotFound();
        $this->postJson("/customers/{$customer->id}/subscription", ['plan_id' => $plan], $this->auth('other-key'))->assertNotFound();
        $this->getJson("/customers/{$customer->id}/invoices", $this->auth('other-key'))->assertOk()->assertJsonCount(0, 'data');
    }
}
