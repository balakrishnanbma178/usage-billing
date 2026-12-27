<?php

namespace App\Services;

use App\Support\SegmentCharge;
use App\Support\SegmentUsage;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * Pure billing math: no database, clock or cache.
 *
 * Each segment (a run of days on one plan version) is charged on its own:
 *   base      = base price     x segment days / cycle days, rounded half up to the minor unit
 *   allowance = included units x segment days / cycle days, rounded up in the customer's favour
 *   overage   = max(0, units - allowance) x rate, rounded half up to the minor unit
 */
class BillingCalculator
{
    /** Micros (10^-6 major) per minor unit (10^-2 major). */
    private const MICROS_PER_MINOR = 10_000;

    public function charge(SegmentUsage $segment, int $cycleDays): SegmentCharge
    {
        $days = $segment->days();

        if ($days < 1 || $days > $cycleDays) {
            throw new \InvalidArgumentException("A segment of {$days} days does not fit a cycle of {$cycleDays} days.");
        }

        $terms = $segment->terms;

        $base = BigInteger::of($terms->basePriceMinor)
            ->multipliedBy($days)
            ->dividedBy($cycleDays, RoundingMode::HalfUp)
            ->toInt();

        $allowed = BigInteger::of($terms->includedUnits)
            ->multipliedBy($days)
            ->dividedBy($cycleDays, RoundingMode::Up)
            ->toInt();

        $overageUnits = max(0, $segment->units - $allowed);

        $overage = BigInteger::of($overageUnits)
            ->multipliedBy($terms->overageRateMicros)
            ->dividedBy(self::MICROS_PER_MINOR, RoundingMode::HalfUp)
            ->toInt();

        return new SegmentCharge($segment, $cycleDays, $base, $allowed, $overageUnits, $overage);
    }
}
