<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * All money in the app is an integer number of nanodollars (1 USD = 1_000_000_000).
 *
 * Pixelforge reports money as exact decimal strings with up to nine decimal
 * places, so nanodollars represent every provider amount exactly and let us
 * do all arithmetic with plain integers. A 64-bit int holds about $9.2 billion.
 */
final class Nanodollars
{
    public const PER_DOLLAR = 1_000_000_000;

    private const DECIMALS = 9;

    /**
     * Parse an exact decimal dollar string ("12.50", "0.046125000") into nanodollars.
     * Never goes through a float.
     */
    public static function fromDecimal(string $amount): int
    {
        if (! preg_match('/^(-)?(\d+)(?:\.(\d+))?$/', trim($amount), $m)) {
            throw new InvalidArgumentException("Not a decimal amount: [{$amount}].");
        }

        $negative = $m[1] === '-';
        $whole = $m[2];
        $fraction = rtrim($m[3] ?? '', '0');

        if (strlen($fraction) > self::DECIMALS) {
            throw new InvalidArgumentException("Amount [{$amount}] is more precise than a nanodollar.");
        }

        $nanos = (int) $whole * self::PER_DOLLAR + (int) str_pad($fraction, self::DECIMALS, '0');

        return $negative ? -$nanos : $nanos;
    }

    /**
     * Exact decimal string with nine places, the same shape Pixelforge uses ("0.046125000").
     */
    public static function toDecimal(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $abs = abs($nanos);

        return sprintf('%s%d.%09d', $sign, intdiv($abs, self::PER_DOLLAR), $abs % self::PER_DOLLAR);
    }

    /**
     * Human format that never hides precision: "$0.046125", "$1.00", "$0.000000001".
     * Trailing zeros beyond the cents are trimmed, nothing is rounded.
     */
    public static function format(int $nanos): string
    {
        $decimal = self::toDecimal($nanos);
        $sign = str_starts_with($decimal, '-') ? '-' : '';
        [$whole, $fraction] = explode('.', ltrim($decimal, '-'));

        $fraction = rtrim($fraction, '0');
        $fraction = str_pad($fraction, 2, '0');

        return "{$sign}\${$whole}.{$fraction}";
    }

    /**
     * Dollars typed by a person ("5", "5.00") into nanodollars.
     */
    public static function fromDollars(int|string $dollars): int
    {
        return self::fromDecimal((string) $dollars);
    }

    /**
     * Compute $value * $numerator / $denominator, rounding half up to the nearest
     * integer. Only for non-negative values, which is all money math here needs.
     */
    public static function mulDivRoundHalfUp(int $value, int $numerator, int $denominator): int
    {
        if ($value < 0 || $numerator < 0 || $denominator <= 0) {
            throw new InvalidArgumentException('mulDivRoundHalfUp expects non-negative inputs.');
        }

        $product = $value * $numerator;

        return intdiv(2 * $product + $denominator, 2 * $denominator);
    }
}
