<?php

namespace App\Pricing;

/**
 * Parsed GET /v1/pricing: current rates plus the token rules used for estimates.
 */
final readonly class PricingTable
{
    /**
     * @param  array<string, array<string, int>>  $outputTokens  quality => size => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  quality => range
     */
    public function __construct(
        public Rates $rates,
        public int $charactersPerTextToken,
        public int $textTokenVarianceBps,
        public int $tokensPerReferenceImage,
        public array $outputTokens,
        public array $reasoningTokens,
    ) {
    }

    /**
     * @param  array<string, mixed>  $pricing  The GET /v1/pricing response body.
     */
    public static function fromApi(array $pricing): self
    {
        $tokens = $pricing['tokens'];

        return new self(
            rates: Rates::fromApi($pricing['rates']),
            charactersPerTextToken: (int) $tokens['characters_per_text_token'],
            // A ratio, not money: 0.15 => 1500 basis points.
            textTokenVarianceBps: (int) round(((float) $tokens['text_token_variance']) * 10_000),
            tokensPerReferenceImage: (int) $tokens['per_reference_image'],
            outputTokens: array_map(fn (array $sizes) => array_map('intval', $sizes), $tokens['output']),
            reasoningTokens: array_map(
                fn (array $range) => ['min' => (int) $range['min'], 'max' => (int) $range['max']],
                $tokens['reasoning'],
            ),
        );
    }

    /** @return list<string> */
    public function qualities(): array
    {
        return array_keys($this->outputTokens);
    }

    /** @return list<string> */
    public function sizes(): array
    {
        return array_keys(array_values($this->outputTokens)[0] ?? []);
    }
}
