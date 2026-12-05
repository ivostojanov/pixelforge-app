<?php

namespace App\Models;

use App\Enums\GenerationStatus;
use App\Pricing\Rates;
use App\Pricing\TokenUsage;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property GenerationStatus $status
 * @property list<string> $reference_images
 */
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'reference_images' => 'array',
            'estimated_price_nano' => 'integer',
            'max_price_nano' => 'integer',
            'markup_bps' => 'integer',
            'provider_cost_nano' => 'integer',
            'price_nano' => 'integer',
            'rate_input_text_nano' => 'integer',
            'rate_input_image_nano' => 'integer',
            'rate_output_nano' => 'integer',
            'rate_reasoning_nano' => 'integer',
            'input_text_tokens' => 'integer',
            'input_image_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'submit_attempts' => 'integer',
            'submission_uncertain' => 'boolean',
            'image_url_expires_at' => 'datetime',
            'last_submit_attempt_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'provider_created_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CreditTransaction, $this> */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }

    /**
     * The exact body we send to POST /v1/generations. It is rebuilt from the
     * stored row on every retry, so the Idempotency-Key always comes with
     * identical parameters.
     *
     * @return array<string, mixed>
     */
    public function toProviderRequest(): array
    {
        $request = [
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'metadata' => ['app_generation_id' => $this->uuid],
        ];

        if ($this->reference_images !== []) {
            $request['reference_images'] = $this->reference_images;
        }

        return $request;
    }

    public function rates(): ?Rates
    {
        if ($this->rate_input_text_nano === null) {
            return null;
        }

        return new Rates(
            inputText: $this->rate_input_text_nano,
            inputImage: $this->rate_input_image_nano,
            output: $this->rate_output_nano,
            reasoning: $this->rate_reasoning_nano,
        );
    }

    public function usage(): ?TokenUsage
    {
        if ($this->output_tokens === null) {
            return null;
        }

        return new TokenUsage(
            inputText: $this->input_text_tokens,
            inputImage: $this->input_image_tokens,
            output: $this->output_tokens,
            reasoning: $this->reasoning_tokens,
        );
    }
}
