<?php

namespace App\Support;

use App\Enums\BillingCycle;
use Carbon\CarbonImmutable;

/** A calendar-aligned billing cycle. The end date is exclusive. */
final readonly class CyclePeriod
{
    private function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public static function containing(BillingCycle $cycle, CarbonImmutable $date): self
    {
        $date = CarbonImmutable::parse($date->toDateString(), 'UTC');

        return match ($cycle) {
            BillingCycle::Monthly => new self($date->startOfMonth(), $date->startOfMonth()->addMonth()),
            BillingCycle::Yearly => new self($date->startOfYear(), $date->startOfYear()->addYear()),
        };
    }

    public function days(): int
    {
        // Both ends are UTC midnight, so every day is exactly 86,400 seconds.
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 86_400);
    }
}
