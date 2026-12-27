<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/** The authenticated tenant, small enough to cache and pass around. */
final readonly class MerchantContext
{
    public function __construct(
        public int $id,
        public string $name,
        public string $currency,
        public string $timezone,
    ) {}

    /** Today's date in the merchant's timezone, as UTC midnight. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->timezone)->toDateString(), 'UTC');
    }
}
