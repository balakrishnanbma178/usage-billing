<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Models\Merchant;
use App\Support\CyclePeriod;
use App\Support\MerchantContext;
use App\Support\Money;
use App\Support\SegmentUsage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Read-only. Every figure comes from the daily rollup, never from usage_events. */
class MerchantDashboard
{
    private const CHURN_LIST_LIMIT = 50;

    public function __construct(private BillingCalculator $calculator, private PlanCatalog $plans) {}

    /**
     * The dashboard, at most dashboard_cache_seconds old.
     *
     * One request rebuilds an expired entry while the others wait for it, so a burst of
     * viewers costs one build and not one each.
     */
    public function get(MerchantContext $merchant): array
    {
        $key = self::cacheKey($merchant->id);

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $rebuild = fn () => Cache::remember($key, config('billing.dashboard_cache_seconds'), fn () => $this->build($merchant));

        try {
            return Cache::lock("{$key}:lock", 10)->block(5, $rebuild);
        } catch (LockTimeoutException) {
            return $rebuild(); // the lock holder is stuck; answer anyway
        }
    }

    public static function forget(int $merchantId): void
    {
        Cache::forget(self::cacheKey($merchantId));
    }

    private static function cacheKey(int $merchantId): string
    {
        return "dashboard:{$merchantId}";
    }

    public function build(MerchantContext $merchant): array
    {
        $today = $merchant->today();
        $cycle = $this->currentCycle($merchant, $today);

        return [
            'merchant' => ['id' => $merchant->id, 'name' => $merchant->name, 'currency' => $merchant->currency, 'timezone' => $merchant->timezone],
            'usage_aggregated_at' => Merchant::whereKey($merchant->id)->first(['usage_aggregated_at'])?->usage_aggregated_at?->toIso8601String(),
            'current_cycle' => $cycle['summary'],
            'projected_overage_revenue' => $cycle['overage'],
            'top_customers' => $this->topCustomers($merchant, $today, $cycle['by_customer']),
            'churn_risk' => $this->churnRisk($merchant, $today),
            'active_plans' => $cycle['plans'],
            'daily_usage' => $this->dailyTrend($merchant, $today),
            'system' => [
                'plan_cache' => ['store' => config('cache.default'), 'ttl_seconds' => config('billing.cache_ttl_seconds')],
                'dashboard_cache_seconds' => config('billing.dashboard_cache_seconds'),
                'aggregation' => ['queue' => config('queue.default'), 'customers_per_job' => config('billing.aggregation.customers_per_job')],
                'usage_rate_limit_per_minute' => config('billing.usage_rate_limit_per_minute'),
            ],
        ];
    }

    /** Usage, allowance and overage for every subscription that was live during the cycle containing today. */
    private function currentCycle(MerchantContext $merchant, CarbonImmutable $today): array
    {
        $byCustomer = [];
        $planCounts = [];
        $planNames = [];
        $units = $allowance = $accrued = $projected = 0;

        foreach (BillingCycle::cases() as $billingCycle) {
            $period = CyclePeriod::containing($billingCycle, $today);
            $rows = $this->segmentRows($merchant->id, $billingCycle, $period);
            $terms = $this->plans->terms($rows->pluck('plan_version_id'));

            foreach ($rows as $row) {
                $plan = $terms[$row->plan_version_id];
                $isOpen = $row->ends_on === null;
                $segment = new SegmentUsage(
                    $plan,
                    $this->date($row->starts_on)->max($period->start),
                    $isOpen ? $period->end : $this->date($row->ends_on),
                    (int) $row->units,
                );

                $now = $this->calculator->charge($segment, $period->days());
                $end = $isOpen
                    ? $this->calculator->charge($this->project($segment, $merchant->timezone), $period->days())
                    : $now;

                $accrued += $now->overageMinor;
                $projected += $end->overageMinor;
                $units += $segment->units;
                $allowance += $now->allowedUnits;

                $customer = &$byCustomer[$row->customer_id];
                $customer['units'] = ($customer['units'] ?? 0) + $segment->units;
                $customer['allowance'] = ($customer['allowance'] ?? 0) + $now->allowedUnits;
                unset($customer);

                if ($isOpen) {
                    $planCounts[$plan->planId] = ($planCounts[$plan->planId] ?? 0) + 1;
                    $planNames[$plan->planId] = ['plan_id' => $plan->planId, 'name' => $plan->planName, 'billing_cycle' => $plan->billingCycle];
                }
            }
        }

        arsort($planCounts);

        return [
            'summary' => ['units' => $units, 'allowance' => $allowance, 'active_subscriptions' => array_sum($planCounts)],
            'overage' => ['projected' => Money::formatMinor($projected), 'accrued' => Money::formatMinor($accrued)],
            'plans' => array_map(fn (int $id, int $n) => $planNames[$id] + ['subscribers' => $n], array_keys($planCounts), $planCounts),
            'by_customer' => $byCustomer,
        ];
    }

    private function segmentRows(int $merchantId, BillingCycle $cycle, CyclePeriod $period)
    {
        $from = $period->start->toDateString();
        $to = $period->end->toDateString();

        return DB::table('subscriptions as s')
            ->join('subscription_segments as seg', 'seg.subscription_id', '=', 's.id')
            ->leftJoin('daily_usages as d', fn ($join) => $join
                ->on('d.customer_id', '=', 's.customer_id')
                ->on('d.usage_date', '>=', 'seg.starts_on')
                ->where('d.usage_date', '>=', $from)
                ->where('d.usage_date', '<', $to)
                ->where(fn ($w) => $w->whereNull('seg.ends_on')->orWhereColumn('d.usage_date', '<', 'seg.ends_on')))
            ->where('s.merchant_id', $merchantId)
            ->where(fn ($q) => $q->whereNull('s.ended_on')->orWhere('s.ended_on', '>', $from))
            ->where('s.billing_cycle', $cycle->value)
            ->where('seg.starts_on', '<', $to)
            ->where(fn ($q) => $q->whereNull('seg.ends_on')->orWhere('seg.ends_on', '>', $from))
            ->groupBy('seg.id', 's.customer_id', 'seg.plan_version_id', 'seg.starts_on', 'seg.ends_on')
            ->select('s.customer_id', 'seg.plan_version_id', 'seg.starts_on', 'seg.ends_on')
            ->selectRaw('COALESCE(SUM(d.units), 0) AS units')
            ->get();
    }

    /** Straight-line run rate to the end of the segment. The first day counts as a full day to avoid wild early figures. */
    private function project(SegmentUsage $segment, string $timezone): SegmentUsage
    {
        $start = CarbonImmutable::parse($segment->start->toDateString(), $timezone);
        $total = $segment->days() * 1440;
        $elapsed = min($total, max(1440, (int) $start->diffInMinutes(CarbonImmutable::now())));

        return new SegmentUsage($segment->terms, $segment->start, $segment->end, intdiv($segment->units * $total, $elapsed));
    }

    private function topCustomers(MerchantContext $merchant, CarbonImmutable $today, array $byCustomer): array
    {
        // Names are fetched afterwards by primary key. Joining customers here lets the optimiser
        // start from that table and walk every tenant's rows.
        $totals = DB::table('daily_usages')
            ->where('merchant_id', $merchant->id)
            ->where('usage_date', '>=', $today->startOfMonth()->toDateString())
            ->where('usage_date', '<', $today->startOfMonth()->addMonth()->toDateString())
            ->groupBy('customer_id')
            ->select('customer_id')
            ->selectRaw('SUM(units) AS units')
            ->orderByDesc('units')
            ->orderBy('customer_id')
            ->limit(5)
            ->get();

        $names = DB::table('customers')->whereIn('id', $totals->pluck('customer_id'))->pluck('name', 'id');

        return $totals
            ->map(function (object $row) use ($byCustomer, $names) {
                $cycle = $byCustomer[$row->customer_id] ?? null;

                return [
                    'customer_id' => (int) $row->customer_id,
                    'name' => $names[$row->customer_id],
                    'units' => (int) $row->units,
                    // Of the allowance for the current cycle, which is longer than a month on yearly plans.
                    'percent_of_allowance' => $cycle && $cycle['allowance'] > 0
                        ? round($cycle['units'] * 100 / $cycle['allowance'], 1)
                        : null,
                ];
            })
            ->all();
    }

    /**
     * Like-for-like windows: the completed days of this month against the same days of last month.
     * On the 1st there are no completed days, so the two previous full months are compared.
     *
     * @return array{current: array{CarbonImmutable, CarbonImmutable}, previous: array{CarbonImmutable, CarbonImmutable}} exclusive ends
     */
    public static function churnWindows(CarbonImmutable $today): array
    {
        $month = $today->startOfMonth();
        $completed = $today->day - 1;

        if ($completed === 0) {
            return [
                'current' => [$month->subMonth(), $month],
                'previous' => [$month->subMonths(2), $month->subMonth()],
            ];
        }

        $previous = $month->subMonth();
        $days = min($completed, $previous->daysInMonth);

        return [
            'current' => [$month, $month->addDays($days)],
            'previous' => [$previous, $previous->addDays($days)],
        ];
    }

    private function churnRisk(MerchantContext $merchant, CarbonImmutable $today): array
    {
        ['current' => $cur, 'previous' => $prev] = self::churnWindows($today);
        $dates = fn (array $range) => [$range[0]->toDateString(), $range[1]->toDateString()];
        $sum = 'SUM(CASE WHEN usage_date >= ? AND usage_date < ? THEN units ELSE 0 END)';

        $drops = DB::table('daily_usages')
            ->where('merchant_id', $merchant->id)
            ->where('usage_date', '>=', $prev[0]->toDateString())
            ->where('usage_date', '<', $cur[1]->toDateString())
            ->groupBy('customer_id')
            ->select('customer_id')
            ->selectRaw("{$sum} AS current_units", $dates($cur))
            ->selectRaw("{$sum} AS previous_units", $dates($prev))
            ->havingRaw("{$sum} * 2 < {$sum}", [...$dates($cur), ...$dates($prev)])
            ->get();

        // Someone who has already left is not at risk of leaving, so keep current subscribers only.
        $names = $drops->pluck('customer_id')->chunk(1000)->flatMap(fn ($ids) => DB::table('subscriptions as s')
            ->join('customers as c', 'c.id', '=', 's.active_customer_id')
            ->whereIn('s.active_customer_id', $ids)
            ->get(['c.id', 'c.name']))->pluck('name', 'id');

        $rows = $drops
            ->filter(fn (object $r) => $names->has($r->customer_id))
            ->map(fn (object $r) => [
                'customer_id' => (int) $r->customer_id,
                'name' => $names[$r->customer_id],
                'previous_units' => (int) $r->previous_units,
                'current_units' => (int) $r->current_units,
                'drop_percent' => round(100 - $r->current_units * 100 / $r->previous_units, 1),
            ])
            ->sortByDesc('drop_percent')
            ->values();

        $describe = fn (array $range) => ['from' => $range[0]->toDateString(), 'to' => $range[1]->subDay()->toDateString()];

        return [
            'compared' => ['current' => $describe($cur), 'previous' => $describe($prev)],
            'total' => $rows->count(),
            'customers' => $rows->take(self::CHURN_LIST_LIMIT)->all(),
        ];
    }

    private function dailyTrend(MerchantContext $merchant, CarbonImmutable $today): array
    {
        $from = $today->subDays(29);

        $units = DB::table('daily_usages')
            ->where('merchant_id', $merchant->id)
            ->where('usage_date', '>=', $from->toDateString())
            ->where('usage_date', '<=', $today->toDateString())
            ->groupBy('usage_date')
            ->selectRaw('usage_date, SUM(units) AS units')
            ->pluck('units', 'usage_date');

        return collect(range(0, 29))
            ->map(fn (int $i) => $from->addDays($i)->toDateString())
            ->map(fn (string $date) => ['date' => $date, 'units' => (int) ($units[$date] ?? 0)])
            ->all();
    }

    private function date(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse(substr($value, 0, 10), 'UTC');
    }
}
