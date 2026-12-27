<?php

namespace App\Support;

/** The charge for one segment of a billing cycle, in minor currency units (paise). */
final readonly class SegmentCharge
{
    public function __construct(
        public SegmentUsage $segment,
        public int $cycleDays,
        public int $baseMinor,
        public int $allowedUnits,
        public int $overageUnits,
        public int $overageMinor,
    ) {}

    public function totalMinor(): int
    {
        return $this->baseMinor + $this->overageMinor;
    }
}
