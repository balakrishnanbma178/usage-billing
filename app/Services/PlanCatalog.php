<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Support\PlanTerms;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The only place that writes plans, and the only place that caches them.
 *
 * plan_version:{id}    immutable row, so it can never be stale and needs no invalidation
 * merchant_plans:{id}  the "current price" list, dropped after commit whenever a plan changes
 */
class PlanCatalog
{
    /**
     * @param  iterable<int>  $versionIds
     * @return array<int, PlanTerms> keyed by version id
     */
    public function terms(iterable $versionIds): array
    {
        $ids = collect($versionIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $cached = collect(Cache::many($ids->map($this->versionKey(...))->all()))->filter();
        $missing = $ids->reject(fn (int $id) => $cached->has($this->versionKey($id)));

        if ($missing->isNotEmpty()) {
            $loaded = PlanVersion::with('plan')->findMany($missing)
                ->mapWithKeys(fn (PlanVersion $v) => [$this->versionKey($v->id) => $v->terms()->toArray()]);

            Cache::putMany($loaded->all(), config('billing.cache_ttl_seconds'));
            $cached = $cached->merge($loaded);
        }

        return $cached->map(PlanTerms::fromArray(...))
            ->keyBy(fn (PlanTerms $t) => $t->versionId)
            ->all();
    }

    /** @return list<PlanTerms> each plan's current version */
    public function currentForMerchant(int $merchantId): array
    {
        $rows = Cache::remember(
            $this->merchantKey($merchantId),
            config('billing.cache_ttl_seconds'),
            fn () => Plan::with('currentVersion.plan')->where('merchant_id', $merchantId)->orderBy('id')->get()
                ->map(fn (Plan $p) => $p->currentVersion->terms()->toArray())
                ->all(),
        );

        return array_map(PlanTerms::fromArray(...), $rows);
    }

    public function create(int $merchantId, string $name, BillingCycle $cycle, int $baseMinor, int $included, int $rateMicros): PlanTerms
    {
        return DB::transaction(function () use ($merchantId, $name, $cycle, $baseMinor, $included, $rateMicros) {
            $plan = Plan::create(['merchant_id' => $merchantId, 'name' => $name, 'billing_cycle' => $cycle]);

            return $this->addVersion($plan, 1, $baseMinor, $included, $rateMicros);
        });
    }

    /** Existing subscribers stay on the version they signed up to; new ones get this price. */
    public function reprice(int $merchantId, int $planId, int $baseMinor, int $included, int $rateMicros): PlanTerms
    {
        return DB::transaction(function () use ($merchantId, $planId, $baseMinor, $included, $rateMicros) {
            $plan = Plan::where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($planId);

            return $this->addVersion($plan, 1 + (int) $plan->versions()->max('version'), $baseMinor, $included, $rateMicros);
        });
    }

    private function addVersion(Plan $plan, int $version, int $baseMinor, int $included, int $rateMicros): PlanTerms
    {
        $row = $plan->versions()->create([
            'version' => $version,
            'base_price_minor' => $baseMinor,
            'included_units' => $included,
            'overage_rate_micros' => $rateMicros,
        ]);

        // After commit: forgetting earlier would let a concurrent reader put the old price back.
        DB::afterCommit(fn () => Cache::forget($this->merchantKey($plan->merchant_id)));

        return $row->setRelation('plan', $plan)->terms();
    }

    private function versionKey(int $id): string
    {
        return "plan_version:{$id}";
    }

    private function merchantKey(int $merchantId): string
    {
        return "merchant_plans:{$merchantId}";
    }
}
