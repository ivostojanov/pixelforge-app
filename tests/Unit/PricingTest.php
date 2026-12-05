<?php

use App\Pricing\CostCalculator;
use App\Pricing\PriceEstimator;
use App\Pricing\PricingTable;
use App\Pricing\Rates;
use App\Pricing\TokenUsage;

beforeEach(function () {
    $this->calculator = new CostCalculator(markupBps: 2500);
    $this->rates = Rates::fromApi(pricingPayload()['rates']);
});

it('stores rates as nanodollars per million tokens', function () {
    expect($this->rates)->toEqual(new Rates(5_000_000_000, 10_000_000_000, 40_000_000_000, 12_500_000_000));
});

it('computes provider cost exactly: usage tokens x the generation rates', function () {
    // The succeeded generation from the docs: 12 text, 765 image, 6450 output, 3184 reasoning.
    $cost = $this->calculator->providerCost(new TokenUsage(12, 765, 6450, 3184), $this->rates);

    // 0.000060 + 0.007650 + 0.258000 + 0.039800
    expect($cost)->toBe(305_510_000);
});

it('matches the cost_usd in the GET /v1/usage example', function () {
    $cost = $this->calculator->providerCost(new TokenUsage(41, 0, 3300, 2950), $this->rates);

    expect($cost)->toBe(169_080_000); // "0.169080000"
});

it('bills at the rates stored on the generation, not the current ones', function () {
    $usage = new TokenUsage(100, 0, 1000, 1000);
    $oldRates = new Rates(5_000_000_000, 10_000_000_000, 40_000_000_000, 12_500_000_000);
    $newRates = new Rates(6_000_000_000, 10_000_000_000, 50_000_000_000, 12_500_000_000);

    expect($this->calculator->providerCost($usage, $oldRates))->toBe(53_000_000)
        ->and($this->calculator->providerCost($usage, $newRates))->toBe(63_100_000);
});

it('prices at cost plus 25%', function () {
    expect($this->calculator->userPrice(305_510_000))->toBe(381_887_500)
        ->and($this->calculator->userPrice(169_080_000))->toBe(211_350_000)
        ->and($this->calculator->userPrice(0))->toBe(0);
});

it('rounds the user price half up to a nanodollar', function (int $cost, int $price) {
    expect($this->calculator->userPrice($cost))->toBe($price);
})->with([
    [1, 1],          // 1.25
    [2, 3],          // 2.5  -> up
    [3, 4],          // 3.75
    [5_001, 6_251],  // 6251.25
    [5_002, 6_253],  // 6252.5 -> up
]);

it('uses the markup stored on the generation when given', function () {
    expect($this->calculator->userPrice(1_000, markupBps: 5000))->toBe(1_500);
});

it('reproduces the docs worked example for the most a generation can cost', function () {
    $table = PricingTable::fromApi(pricingPayload());
    $estimate = (new PriceEstimator($this->calculator))->estimate($table, 400, '1536x1024', 'high', 2);

    expect($estimate->maxTokens)->toEqual(new TokenUsage(115, 1530, 6450, 8000))
        ->and($estimate->maxCost)->toBe(373_875_000)   // $0.373875 per the docs
        ->and($estimate->maxPrice)->toBe(467_343_750); // + 25%
});

it('estimates the expected price from the text estimate and mid-range reasoning', function () {
    $table = PricingTable::fromApi(pricingPayload());
    // 45 characters -> ceil(45 / 4) = 12 text tokens; max 12 x 1.15 = 13.8 -> 14.
    $estimate = (new PriceEstimator($this->calculator))->estimate($table, 45, '1024x1024', 'medium', 0);

    expect($estimate->expectedTokens)->toEqual(new TokenUsage(12, 0, 1100, 1100))
        ->and($estimate->maxTokens)->toEqual(new TokenUsage(14, 0, 1100, 2000))
        ->and($estimate->expectedCost)->toBe(57_810_000)
        ->and($estimate->expectedPrice)->toBe(72_262_500)
        ->and($estimate->maxCost)->toBe(69_070_000)
        ->and($estimate->maxPrice)->toBe(86_337_500);
});

it('never underestimates the maximum', function () {
    $table = PricingTable::fromApi(pricingPayload());
    $estimator = new PriceEstimator($this->calculator);

    foreach ([0, 1, 7, 45, 401, 4000] as $characters) {
        $estimate = $estimator->estimate($table, $characters, '1024x1536', 'low', 4);
        $textEstimate = (int) ceil($characters / 4);

        expect($estimate->maxTokens->inputText)->toBeGreaterThanOrEqual((int) floor($textEstimate * 1.15))
            ->and($estimate->maxPrice)->toBeGreaterThanOrEqual($estimate->expectedPrice);
    }
});
