<?php

namespace App\Pricing;

use App\Support\Nanodollars;

/**
 * Pixelforge rates, in nanodollars per 1M tokens (so "12.50" USD/1M is 12_500_000_000).
 *
 * Every generation carries the rates it is billed at, fixed when it was created.
 * We store those on the generation and always bill from them, never from the
 * current price list.
 */
final readonly class Rates
{
    public function __construct(
        public int $inputText,
        public int $inputImage,
        public int $output,
        public int $reasoning,
    ) {
    }

    /**
     * @param  array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}  $rates
     */
    public static function fromApi(array $rates): self
    {
        return new self(
            inputText: Nanodollars::fromDecimal($rates['input_text_tokens']),
            inputImage: Nanodollars::fromDecimal($rates['input_image_tokens']),
            output: Nanodollars::fromDecimal($rates['output_tokens']),
            reasoning: Nanodollars::fromDecimal($rates['reasoning_tokens']),
        );
    }
}
