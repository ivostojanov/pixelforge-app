<?php

namespace Database\Factories;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'status' => GenerationStatus::Pending,
            'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimated_price_nano' => 70_000_000,
            'max_price_nano' => 100_000_000,
            'markup_bps' => 2500,
        ];
    }

    /**
     * Accepted by Pixelforge: has a provider id and the standard rates.
     */
    public function queued(string $providerId = 'gen_test'): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Queued,
            'provider_id' => $providerId,
            'rate_input_text_nano' => 5_000_000_000,
            'rate_input_image_nano' => 10_000_000_000,
            'rate_output_nano' => 40_000_000_000,
            'rate_reasoning_nano' => 12_500_000_000,
            'last_checked_at' => now(),
        ]);
    }
}
