<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\ErrorMessages;
use App\Support\Nanodollars;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Generation
 */
class GenerationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $imageExpired = $this->image_url_expires_at?->isPast() ?? false;

        return [
            'id' => $this->uuid,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,
            'status' => $this->status->value,
            'is_final' => $this->status->isFinal(),
            'retrying' => $this->status === GenerationStatus::Pending && $this->submit_attempts > 1,
            'submit_attempts' => $this->submit_attempts,
            'estimated_price' => Nanodollars::format($this->estimated_price_nano),
            'max_price' => Nanodollars::format($this->max_price_nano),
            'price' => $this->price_nano === null ? null : Nanodollars::format($this->price_nano),
            'price_exact' => $this->price_nano === null ? null : Nanodollars::toDecimal($this->price_nano),
            'usage' => $this->output_tokens === null ? null : [
                'input_text' => $this->input_text_tokens,
                'input_image' => $this->input_image_tokens,
                'output' => $this->output_tokens,
                'reasoning' => $this->reasoning_tokens,
            ],
            'image_url' => $imageExpired ? null : $this->image_url,
            'image_expired' => $this->image_url !== null && $imageExpired,
            'error' => $this->status === GenerationStatus::Failed
                ? ErrorMessages::forUser($this->error_code, $this->error_message)
                : null,
            'created_at' => $this->created_at->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
