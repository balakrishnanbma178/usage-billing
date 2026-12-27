<?php

namespace Tests\Unit;

use App\Enums\BillingCycle;
use App\Services\BillingCalculator;
use App\Support\CyclePeriod;
use App\Support\Money;
use App\Support\PlanTerms;
use App\Support\SegmentUsage;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BillingCalculatorTest extends TestCase
{
    /** Plan: 3,000.00 base, 30,000 units included, 0.10 per extra unit, unless overridden. */
    private function charge(int $days, int $cycleDays, int $units, int $base = 300_000, int $included = 30_000, int $rate = 100_000)
    {
        $start = CarbonImmutable::parse('2026-01-01', 'UTC');

        return (new BillingCalculator)->charge(
            new SegmentUsage(new PlanTerms(1, 1, 'Plan', 'monthly', $base, $included, $rate), $start, $start->addDays($days), $units),
            $cycleDays,
        );
    }

    #[DataProvider('overageCases')]
    public function test_overage_on_a_full_cycle(int $units, int $overageUnits, int $overageMinor): void
    {
        $charge = $this->charge(30, 30, $units);

        $this->assertSame(300_000, $charge->baseMinor);
        $this->assertSame(30_000, $charge->allowedUnits);
        $this->assertSame($overageUnits, $charge->overageUnits);
        $this->assertSame($overageMinor, $charge->overageMinor);
        $this->assertSame(300_000 + $overageMinor, $charge->totalMinor());
    }

    public static function overageCases(): array
    {
        return [
            'no usage' => [0, 0, 0],
            'one unit under' => [29_999, 0, 0],
            'exactly at the allowance' => [30_000, 0, 0],
            'one unit over' => [30_001, 1, 10],
            'well over' => [45_000, 15_000, 150_000],
        ];
    }

    #[DataProvider('prorationCases')]
    public function test_proration(int $days, int $cycleDays, int $base, int $allowed): void
    {
        $charge = $this->charge($days, $cycleDays, 0);

        $this->assertSame($base, $charge->baseMinor);
        $this->assertSame($allowed, $charge->allowedUnits);
    }

    public static function prorationCases(): array
    {
        return [
            'half of 30 days' => [15, 30, 150_000, 15_000],
            'last day of a 31-day month' => [1, 31, 9_677, 968], // 9677.42 down, 967.7 units up
            'all but one day' => [30, 31, 290_323, 29_033],      // 290322.58 up
            'last day of February' => [1, 28, 10_714, 1_072],
            'last day of a leap February' => [1, 29, 10_345, 1_035],
            'one day of a leap year' => [1, 366, 820, 82],
        ];
    }

    public function test_overage_is_measured_against_the_prorated_allowance(): void
    {
        // 20,000 units would fit the full allowance, but only 15,000 are included for half a month.
        $this->assertSame(5_000, $this->charge(15, 30, 20_000)->overageUnits);
    }

    public function test_a_rate_below_one_paisa_is_not_lost(): void
    {
        // 0.0025 per unit: one unit rounds to nothing, 1,000,000 units are 2,500.00.
        $this->assertSame(0, $this->charge(30, 30, 1, included: 0, rate: 2_500)->overageMinor);
        $this->assertSame(1, $this->charge(30, 30, 2, included: 0, rate: 2_500)->overageMinor); // 0.5 rounds up
        $this->assertSame(250_000, $this->charge(30, 30, 1_000_000, included: 0, rate: 2_500)->overageMinor);
    }

    public function test_large_volumes_do_not_overflow(): void
    {
        // units x micros is 10^19 here, beyond a 64-bit integer.
        $this->assertSame(1_000_000_000_000_000, $this->charge(30, 30, 10_000_000_000, included: 0, rate: 1_000_000_000)->overageMinor);
    }

    public function test_free_plan_with_no_allowance(): void
    {
        $charge = $this->charge(30, 30, 10, base: 0, included: 0);

        $this->assertSame(100, $charge->totalMinor());
    }

    public function test_a_segment_longer_than_its_cycle_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->charge(32, 31, 0);
    }

    public function test_cycle_lengths(): void
    {
        $days = fn (BillingCycle $c, string $d) => CyclePeriod::containing($c, CarbonImmutable::parse($d, 'UTC'))->days();

        $this->assertSame(31, $days(BillingCycle::Monthly, '2026-12-31'));
        $this->assertSame(28, $days(BillingCycle::Monthly, '2027-02-10'));
        $this->assertSame(29, $days(BillingCycle::Monthly, '2028-02-10'));
        $this->assertSame(365, $days(BillingCycle::Yearly, '2027-06-01'));
        $this->assertSame(366, $days(BillingCycle::Yearly, '2028-06-01'));
    }

    public function test_money_conversion_is_exact(): void
    {
        $this->assertSame(114, Money::toMinor('1.14')); // (int) (1.14 * 100) is 113
        $this->assertSame(2_500, Money::toMicros('0.0025'));
        $this->assertSame('0.05', Money::formatMinor(5));
    }
}
