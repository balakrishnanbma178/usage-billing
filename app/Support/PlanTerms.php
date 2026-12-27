<?php

namespace App\Support;

/** Immutable pricing of one plan version. */
final readonly class PlanTerms
{
    public function __construct(
        public int $versionId,
        public int $planId,
        public string $planName,
        public string $billingCycle,
        public int $basePriceMinor,
        public int $includedUnits,
        public int $overageRateMicros,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
