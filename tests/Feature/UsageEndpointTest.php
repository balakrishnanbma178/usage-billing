<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Merchant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UsageEndpointTest extends TestCase
{
    use RefreshDatabase;

    private Merchant $acme;

    private Customer $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 12:00:00');
        $this->acme = $this->merchant();
        $this->buyer = $this->customer($this->acme);
    }

    private function send(array $body = [], ?string $key = 'evt-1', string $apiKey = 'test-key')
    {
        return $this->postJson('/usage', $body + ['customer_id' => $this->buyer->id, 'units' => 5],
            $this->auth($apiKey) + ($key === null ? [] : ['Idempotency-Key' => $key]));
    }

    public function test_records_an_event(): void
    {
        $this->send()->assertCreated()->assertHeader('Idempotent-Replayed', 'false')
            ->assertJson(['customer_id' => $this->buyer->id, 'units' => 5, 'usage_date' => '2026-12-22']);

        $this->assertDatabaseCount('usage_events', 1);
    }

    public function test_a_retry_returns_the_same_event_and_counts_once(): void
    {
        $first = $this->send()->assertCreated();
        $this->travel(3)->minutes();
        $second = $this->send()->assertOk()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(5, (int) DB::table('usage_events')->sum('units'));
    }

    public function test_a_reused_key_with_a_different_body_is_a_conflict(): void
    {
        $this->send(['units' => 5])->assertCreated();
        $this->send(['units' => 6])->assertConflict()->assertJson(['error' => 'idempotency_key_reused']);
        $this->assertSame(5, (int) DB::table('usage_events')->sum('units'));
    }

    public function test_keys_belong_to_one_merchant(): void
    {
        $other = $this->customer($this->merchant('other-key'));

        $this->send()->assertCreated();
        $this->send(['customer_id' => $other->id], 'evt-1', 'other-key')->assertCreated();
        $this->assertDatabaseCount('usage_events', 2);
    }

    public function test_cannot_record_for_another_merchants_customer(): void
    {
        $other = $this->customer($this->merchant('other-key'));

        $this->send(['customer_id' => $other->id])->assertNotFound();
        $this->assertDatabaseCount('usage_events', 0);
    }

    public function test_requires_a_valid_api_key(): void
    {
        $this->send(apiKey: 'wrong')->assertUnauthorized();
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_invalid_input(array $body, ?string $key = 'evt-1'): void
    {
        $this->send($body, $key)->assertUnprocessable();
        $this->assertDatabaseCount('usage_events', 0);
    }

    public static function invalidBodies(): array
    {
        return [
            'no idempotency key' => [[], null],
            'malformed idempotency key' => [[], 'has spaces'],
            'zero units' => [['units' => 0]],
            'negative units' => [['units' => -5]],
            'fractional units' => [['units' => 1.5]],
            'time without zone' => [['occurred_at' => '2026-12-22T10:00:00']],
            'in the future' => [['occurred_at' => '2026-12-22T12:06:00Z']],
        ];
    }

    public function test_the_usage_day_follows_the_merchants_timezone(): void
    {
        // 19:00 UTC on the 21st is 00:30 on the 22nd in Kolkata.
        $this->send(['occurred_at' => '2026-12-21T19:00:00Z'])->assertCreated()->assertJson(['usage_date' => '2026-12-22']);
    }

    public function test_late_events_are_accepted_for_24_hours_after_the_day_ends(): void
    {
        // The 20th ends in Kolkata at 18:30 UTC, so its window closes at 18:30 UTC on the 21st.
        $this->travelTo('2026-12-21 18:29:59');
        $this->send(['occurred_at' => '2026-12-20T10:00:00Z'], 'in-time')->assertCreated();

        $this->travelTo('2026-12-21 18:30:00');
        $this->send(['occurred_at' => '2026-12-20T10:00:00Z'], 'too-late')->assertUnprocessable()->assertJson(['error' => 'usage_window_closed']);

        // Retrying the accepted one after the window still works.
        $this->send(['occurred_at' => '2026-12-20T10:00:00Z'], 'in-time')->assertOk();
    }

    public function test_rate_limit_is_per_merchant(): void
    {
        config(['billing.usage_rate_limit_per_minute' => 2]);
        $other = $this->customer($this->merchant('other-key'));

        $this->send([], 'a')->assertCreated();
        $this->send([], 'b')->assertCreated();
        $this->send([], 'c')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->send(['customer_id' => $other->id], 'c', 'other-key')->assertCreated();
    }

    public function test_a_warm_request_runs_a_single_query(): void
    {
        $this->send([], 'warm-up')->assertCreated();

        DB::enableQueryLog();
        $this->send([], 'measured')->assertCreated();
        $this->assertCount(1, DB::getQueryLog());
    }
}
