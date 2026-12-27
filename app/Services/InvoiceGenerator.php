<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\CyclePeriod;
use App\Support\SegmentCharge;
use App\Support\SegmentUsage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InvoiceGenerator
{
    public function __construct(
        private UsageAggregator $aggregator,
        private BillingCalculator $calculator,
        private PlanCatalog $plans,
    ) {}

    /**
     * Invoice the oldest unbilled period of a subscription, if it is due.
     *
     * $periodStart is the period the caller saw as due. If another worker has billed it in the
     * meantime the values differ and nothing happens; the unique index on
     * (subscription_id, period_start) backs that up.
     */
    public function generate(int $subscriptionId, CarbonImmutable $periodStart, CarbonImmutable $now): ?Invoice
    {
        return DB::transaction(function () use ($subscriptionId, $periodStart, $now) {
            $subscription = Subscription::with('merchant')->lockForUpdate()->find($subscriptionId);

            if (! $subscription?->bill_at || $subscription->bill_at->gt($now) || ! $subscription->unbilled_from->equalTo($periodStart)) {
                return null;
            }

            $periodEnd = $subscription->nextPeriodEnd();
            $cycle = CyclePeriod::containing($subscription->billing_cycle, $periodStart);

            // Final pass over the raw events, so the bill never depends on when the rollup last ran.
            $this->aggregator->aggregate($subscription->merchant_id, [$subscription->customer_id], $periodStart, $periodEnd);

            $charges = $this->segmentUsages($subscription, $periodStart, $periodEnd)
                ->map(fn (SegmentUsage $s) => $this->calculator->charge($s, $cycle->days()));

            $invoice = $this->store($subscription, $periodStart, $periodEnd, $charges, $now);

            $subscription->unbilled_from = $periodEnd;
            $subscription->scheduleNextBill($subscription->merchant->timezone);
            $subscription->save();

            return $invoice;
        });
    }

    /** @return Collection<int, SegmentUsage> */
    private function segmentUsages(Subscription $subscription, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $segments = $subscription->segments()
            ->where('starts_on', '<', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $from->toDateString()))
            ->get();

        $terms = $this->plans->terms($segments->pluck('plan_version_id'));

        return $segments->map(function ($segment) use ($subscription, $terms, $from, $to) {
            $start = $segment->starts_on->max($from);
            $end = $segment->ends_on ? $segment->ends_on->min($to) : $to;

            $units = (int) DB::table('daily_usages')
                ->where('customer_id', $subscription->customer_id)
                ->where('usage_date', '>=', $start->toDateString())
                ->where('usage_date', '<', $end->toDateString())
                ->sum('units');

            return new SegmentUsage($terms[$segment->plan_version_id], $start, $end, $units);
        });
    }

    /** @param Collection<int, SegmentCharge> $charges */
    private function store(Subscription $subscription, CarbonImmutable $from, CarbonImmutable $to, Collection $charges, CarbonImmutable $now): Invoice
    {
        $invoice = Invoice::create([
            'merchant_id' => $subscription->merchant_id,
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'period_start' => $from,
            'period_end' => $to,
            'currency' => $subscription->merchant->currency,
            'base_minor' => $charges->sum(fn (SegmentCharge $c) => $c->baseMinor),
            'overage_minor' => $charges->sum(fn (SegmentCharge $c) => $c->overageMinor),
            'total_minor' => $charges->sum(fn (SegmentCharge $c) => $c->totalMinor()),
            'issued_at' => $now,
        ]);

        $invoice->lines()->createMany($charges->map(fn (SegmentCharge $c) => [
            'plan_version_id' => $c->segment->terms->versionId,
            'plan_name' => $c->segment->terms->planName,
            'period_start' => $c->segment->start,
            'period_end' => $c->segment->end,
            'days' => $c->segment->days(),
            'cycle_days' => $c->cycleDays,
            'base_minor' => $c->baseMinor,
            'units_used' => $c->segment->units,
            'units_allowed' => $c->allowedUnits,
            'overage_units' => $c->overageUnits,
            'overage_rate_micros' => $c->segment->terms->overageRateMicros,
            'overage_minor' => $c->overageMinor,
        ]));

        return $invoice;
    }
}
