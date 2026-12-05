<?php

namespace App\Pricing;

use App\Support\Nanodollars;

final readonly class PriceEstimate
{
    public function __construct(
        public TokenUsage $expectedTokens,
        public TokenUsage $maxTokens,
        public int $expectedCost,
        public int $maxCost,
        public int $expectedPrice,
        public int $maxPrice,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'expected_price' => Nanodollars::format($this->expectedPrice),
            'max_price' => Nanodollars::format($this->maxPrice),
            'expected_price_nano' => $this->expectedPrice,
            'max_price_nano' => $this->maxPrice,
            'tokens' => [
                'input_text' => ['expected' => $this->expectedTokens->inputText, 'max' => $this->maxTokens->inputText],
                'input_image' => ['expected' => $this->expectedTokens->inputImage, 'max' => $this->maxTokens->inputImage],
                'output' => ['expected' => $this->expectedTokens->output, 'max' => $this->maxTokens->output],
                'reasoning' => ['expected' => $this->expectedTokens->reasoning, 'max' => $this->maxTokens->reasoning],
            ],
        ];
    }
}
