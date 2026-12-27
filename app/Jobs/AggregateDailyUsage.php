<?php

namespace App\Jobs;

use App\Models\Merchant;
use App\Services\UsageAggregator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Rolls up one chunk of a merchant's customers. Unique, so a slow queue does not pile up copies. */
class AggregateDailyUsage implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [5, 30, 120];

    public int $uniqueFor = 600;

    /** @param list<int> $customerIds */
    public function __construct(
        public int $merchantId,
        public array $customerIds,
        public string $from,
        public string $to, // exclusive
    ) {}

    public function uniqueId(): string
    {
        return "{$this->merchantId}:{$this->customerIds[0]}:{$this->from}:{$this->to}";
    }

    public function handle(UsageAggregator $aggregator): void
    {
        $startedAt = now();

        $aggregator->aggregate(
            $this->merchantId,
            $this->customerIds,
            CarbonImmutable::parse($this->from, 'UTC'),
            CarbonImmutable::parse($this->to, 'UTC'),
        );

        Merchant::whereKey($this->merchantId)->update(['usage_aggregated_at' => $startedAt]);
    }
}
