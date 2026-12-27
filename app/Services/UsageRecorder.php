<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Support\MerchantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class UsageRecorder
{
    public function __construct(private TenantLookup $tenants) {}

    /**
     * Store an event exactly once per (merchant, idempotency key).
     *
     * The unique index decides who wins, not a prior SELECT, so concurrent retries are safe.
     *
     * @return array{event: object, created: bool}
     */
    public function record(MerchantContext $merchant, int $customerId, string $key, int $units, ?CarbonImmutable $occurredAt): array
    {
        if (! $this->tenants->ownsCustomer($merchant->id, $customerId)) {
            throw new BusinessRuleException('customer_not_found', 'No such customer for this merchant.', 404);
        }

        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $at = $occurredAt?->utc()->startOfSecond();

        if ($error = $this->windowError($merchant, $at ?? $now, $now)) {
            // A retry of an event that was accepted in time must still succeed.
            $existing = $this->find($merchant->id, $key);

            return $existing ? $this->replay($existing, $customerId, $units, $at) : throw $error;
        }

        $event = [
            'merchant_id' => $merchant->id,
            'customer_id' => $customerId,
            'idempotency_key' => $key,
            'units' => $units,
            'usage_date' => ($at ?? $now)->setTimezone($merchant->timezone)->toDateString(),
            'occurred_at' => ($at ?? $now)->toDateTimeString(),
            'created_at' => $now->toDateTimeString(),
        ];

        try {
            $id = DB::table('usage_events')->insertGetId($event);
        } catch (UniqueConstraintViolationException) {
            return $this->replay($this->find($merchant->id, $key), $customerId, $units, $at);
        }

        return ['event' => (object) (['id' => $id] + $event), 'created' => true];
    }

    private function windowError(MerchantContext $merchant, CarbonImmutable $at, CarbonImmutable $now): ?BusinessRuleException
    {
        if ($at->gt($now->addMinutes(config('billing.future_skew_minutes')))) {
            return new BusinessRuleException('occurred_in_future', 'occurred_at is in the future.', 422);
        }

        $closesAt = $at->setTimezone($merchant->timezone)->startOfDay()->addDay()
            ->addHours(config('billing.late_window_hours'));

        return $closesAt->lte($now)
            ? new BusinessRuleException('usage_window_closed', 'That usage day is closed and no longer accepts events.', 422)
            : null;
    }

    private function replay(object $event, int $customerId, int $units, ?CarbonImmutable $at): array
    {
        $same = (int) $event->customer_id === $customerId
            && (int) $event->units === $units
            && ($at === null || $at->equalTo(CarbonImmutable::parse($event->occurred_at, 'UTC')));

        if (! $same) {
            throw new BusinessRuleException('idempotency_key_reused', 'This Idempotency-Key was already used for a different event.');
        }

        return ['event' => $event, 'created' => false];
    }

    private function find(int $merchantId, string $key): ?object
    {
        return DB::table('usage_events')->where('merchant_id', $merchantId)->where('idempotency_key', $key)->first();
    }
}
