<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** Usage recorded while one plan version was in force. The end date is exclusive. */
final readonly class SegmentUsage
{
    public function __construct(
        public PlanTerms $terms,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
        public int $units,
    ) {}

    public function days(): int
    {
        // Both ends are UTC midnight, so every day is exactly 86,400 seconds.
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 86_400);
    }
}
