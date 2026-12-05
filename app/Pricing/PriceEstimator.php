<?php

namespace App\Pricing;

/**
 * Up-front price for a generation, before Pixelforge tells us the real token counts.
 *
 * Output and image tokens are exact. Text tokens are ceil(chars / 4) +/- 15%, and
 * reasoning tokens fall in a range per quality. We give two numbers:
 *  - expected: the text estimate and the middle of the reasoning range (what we show as "about")
 *  - max: the top of both ranges (what we show as "at most" and reserve from the balance)
 */
final class PriceEstimator
{
    public function __construct(private readonly CostCalculator $calculator)
    {
    }

    public function estimate(
        PricingTable $table,
        int $promptCharacters,
        string $size,
        string $quality,
        int $referenceImageCount,
    ): PriceEstimate {
        $textTokens = intdiv($promptCharacters + $table->charactersPerTextToken - 1, $table->charactersPerTextToken);
        // Round the upper bound up so the maximum is never an underestimate.
        $maxTextTokens = intdiv($textTokens * (10_000 + $table->textTokenVarianceBps) + 9_999, 10_000);

        $imageTokens = $referenceImageCount * $table->tokensPerReferenceImage;
        $outputTokens = $table->outputTokens[$quality][$size];
        $reasoning = $table->reasoningTokens[$quality];

        $expected = new TokenUsage($textTokens, $imageTokens, $outputTokens, intdiv($reasoning['min'] + $reasoning['max'], 2));
        $max = new TokenUsage($maxTextTokens, $imageTokens, $outputTokens, $reasoning['max']);

        $expectedCost = $this->calculator->providerCost($expected, $table->rates);
        $maxCost = $this->calculator->providerCost($max, $table->rates);

        return new PriceEstimate(
            expectedTokens: $expected,
            maxTokens: $max,
            expectedCost: $expectedCost,
            maxCost: $maxCost,
            expectedPrice: $this->calculator->userPrice($expectedCost),
            maxPrice: $this->calculator->userPrice($maxCost),
        );
    }
}
