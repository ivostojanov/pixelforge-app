<?php

namespace App\Pricing;

use App\Support\Nanodollars;
use Illuminate\Support\Facades\Log;

/**
 * The only place that turns tokens into money.
 *
 *   provider cost = sum(tokens x rate per 1M) / 1M      (exact, in nanodollars)
 *   user price    = provider cost x (1 + markup)        (rounded half up to a nanodollar)
 */
final class CostCalculator
{
    private const TOKENS_PER_RATE_UNIT = 1_000_000;

    private const BPS = 10_000;

    public function __construct(private readonly int $markupBps)
    {
    }

    /**
     * What Pixelforge charges us. With rates quoted to at most three decimals
     * (Pixelforge quotes two) this division is always exact; the products are
     * summed before dividing so nothing is lost per token type either way.
     */
    public function providerCost(TokenUsage $usage, Rates $rates): int
    {
        $numerator = $usage->inputText * $rates->inputText
            + $usage->inputImage * $rates->inputImage
            + $usage->output * $rates->output
            + $usage->reasoning * $rates->reasoning;

        if ($numerator % self::TOKENS_PER_RATE_UNIT !== 0) {
            Log::warning('Pixelforge cost is not a whole number of nanodollars; rounding half up.', [
                'numerator' => $numerator,
            ]);
        }

        return Nanodollars::mulDivRoundHalfUp($numerator, 1, self::TOKENS_PER_RATE_UNIT);
    }

    /**
     * What we charge the user: cost plus markup, rounded half up to a nanodollar.
     */
    public function userPrice(int $providerCost, ?int $markupBps = null): int
    {
        $markupBps ??= $this->markupBps;

        return Nanodollars::mulDivRoundHalfUp($providerCost, self::BPS + $markupBps, self::BPS);
    }

    public function markupBps(): int
    {
        return $this->markupBps;
    }
}
