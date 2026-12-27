<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class UsageAggregator
{
    /**
     * Recompute daily totals for these customers over [$from, $to).
     *
     * Totals are rebuilt from the raw events and overwritten, never incremented, so running
     * this twice, or retrying it half way, cannot double-count.
     *
     * @param  list<int>  $customerIds
     */
    public function aggregate(int $merchantId, array $customerIds, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $rows = DB::table('usage_events')
            ->select('customer_id', 'usage_date')
            ->selectRaw('SUM(units) AS units, COUNT(*) AS events_count')
            ->whereIn('customer_id', $customerIds)
            ->where('usage_date', '>=', $from->toDateString())
            ->where('usage_date', '<', $to->toDateString())
            ->groupBy('customer_id', 'usage_date')
            ->get()
            ->map(fn (object $r) => (array) $r + ['merchant_id' => $merchantId, 'updated_at' => $now]);

        foreach ($rows->chunk(1000) as $chunk) {
            DB::table('daily_usages')->upsert(
                $chunk->values()->all(),
                ['customer_id', 'usage_date'],
                ['units', 'events_count', 'updated_at'],
            );
        }

        return $rows->count();
    }
}
