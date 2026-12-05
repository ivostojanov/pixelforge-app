<?php

use App\Support\Nanodollars;

it('parses exact decimal strings without floats', function (string $decimal, int $nanos) {
    expect(Nanodollars::fromDecimal($decimal))->toBe($nanos);
})->with([
    ['0.046125000', 46_125_000],
    ['12.50', 12_500_000_000],
    ['5', 5_000_000_000],
    ['0.000000001', 1],
    ['0.373875000', 373_875_000],
    ['-1.5', -1_500_000_000],
    ['0.10000000000', 100_000_000], // extra trailing zeros are still exact
]);

it('refuses amounts finer than a nanodollar', function () {
    Nanodollars::fromDecimal('0.0000000001');
})->throws(InvalidArgumentException::class);

it('refuses things that are not decimals', function (string $value) {
    Nanodollars::fromDecimal($value);
})->throws(InvalidArgumentException::class)->with(['1e-9', 'abc', '', '1.2.3']);

it('round-trips to the nine-decimal format Pixelforge uses', function () {
    expect(Nanodollars::toDecimal(169_080_000))->toBe('0.169080000')
        ->and(Nanodollars::toDecimal(12_500_000_000))->toBe('12.500000000')
        ->and(Nanodollars::toDecimal(-1))->toBe('-0.000000001')
        ->and(Nanodollars::fromDecimal(Nanodollars::toDecimal(381_887_500)))->toBe(381_887_500);
});

it('formats for people without hiding precision', function (int $nanos, string $formatted) {
    expect(Nanodollars::format($nanos))->toBe($formatted);
})->with([
    [0, '$0.00'],
    [1_000_000_000, '$1.00'],
    [46_125_000, '$0.046125'],
    [1, '$0.000000001'],
    [-381_887_500, '-$0.3818875'],
]);

it('rounds half up in mulDiv', function (int $value, int $expected) {
    expect(Nanodollars::mulDivRoundHalfUp($value, 5, 4))->toBe($expected);
})->with([
    [0, 0],
    [1, 1],   // 1.25 -> 1
    [2, 3],   // 2.5  -> 3 (half up)
    [3, 4],   // 3.75 -> 4
    [4, 5],
    [6, 8],   // 7.5  -> 8
]);
