<?php

namespace App\Support;

use Brick\Math\BigDecimal;

/**
 * Prices are stored as integers: amounts in minor units (paise), and per-unit rates in
 * millionths of a major unit, because a realistic rate such as 0.0025 is below one paisa.
 */
final class Money
{
    public static function toMinor(string|int $major): int
    {
        return BigDecimal::of($major)->multipliedBy(100)->toBigInteger()->toInt();
    }

    public static function toMicros(string|int $major): int
    {
        return BigDecimal::of($major)->multipliedBy(1_000_000)->toBigInteger()->toInt();
    }

    public static function formatMinor(int $minor): string
    {
        return (string) BigDecimal::ofUnscaledValue($minor, 2);
    }

    public static function formatMicros(int $micros): string
    {
        return (string) BigDecimal::ofUnscaledValue($micros, 6);
    }
}
