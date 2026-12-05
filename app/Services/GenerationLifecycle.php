<?php

namespace App\Services;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pricing\CostCalculator;
use App\Pricing\Rates;
use App\Pricing\TokenUsage;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The single place where a generation changes state.
 *
 * Pixelforge tells us about a generation three ways: the create response,
 * webhooks and polling. All three hand the generation object to apply(), which
 * locks the row and only ever moves the status forward. Final states never
 * change. Because the charge is recorded in the same transaction as the move
 * to "succeeded", and that move can only happen once, the charge can only
 * happen once, however many times and in whatever order the updates arrive.
 */
class GenerationLifecycle
{
    public function __construct(
        private readonly CostCalculator $calculator,
        private readonly CreditLedger $ledger,
    ) {
    }

    /**
     * @param  array<string, mixed>  $object  A Pixelforge generation object.
     */
    public function apply(Generation $generation, array $object): Generation
    {
        return DB::transaction(function () use ($generation, $object) {
            $generation = Generation::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();

            $this->fillProviderDetails($generation, $object);

            $incoming = GenerationStatus::tryFrom((string) ($object['status'] ?? ''));

            if ($incoming !== null && $generation->status->canMoveTo($incoming)) {
                $this->transition($generation, $incoming, $object);
            } elseif ($incoming === GenerationStatus::Succeeded && $generation->status === GenerationStatus::Succeeded) {
                // A later read of a succeeded generation may carry a fresh image URL.
                $generation->image_url = $object['image_url'] ?? $generation->image_url;
                $generation->image_url_expires_at = $this->time($object['image_url_expires_at'] ?? null) ?? $generation->image_url_expires_at;
            }

            $generation->last_checked_at = now();
            $generation->save();

            return $generation;
        });
    }

    /**
     * Pixelforge refused to create the generation (or we gave up retrying a
     * request it kept refusing). Nothing was created there, so nothing is owed.
     */
    public function reject(Generation $generation, string $errorCode, string $errorMessage): Generation
    {
        return DB::transaction(function () use ($generation, $errorCode, $errorMessage) {
            $generation = Generation::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();

            if ($generation->status !== GenerationStatus::Pending) {
                return $generation;
            }

            $this->markFailed($generation, $errorCode, $errorMessage, now());
            $generation->save();

            return $generation;
        });
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function transition(Generation $generation, GenerationStatus $status, array $object): void
    {
        $generation->status = $status;
        $generation->started_at ??= $this->time($object['started_at'] ?? null);

        if ($status === GenerationStatus::Succeeded) {
            $this->markSucceeded($generation, $object);
        }

        if ($status === GenerationStatus::Failed) {
            $this->markFailed(
                $generation,
                (string) ($object['error']['code'] ?? 'generation_failed'),
                (string) ($object['error']['message'] ?? 'The generation failed.'),
                $this->time($object['completed_at'] ?? null) ?? now(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function markSucceeded(Generation $generation, array $object): void
    {
        $rates = $generation->rates() ?? throw new UnexpectedValueException("Generation {$generation->id} has no rates.");

        if (! is_array($object['usage'] ?? null)) {
            throw new UnexpectedValueException("Succeeded generation {$generation->id} has no usage.");
        }

        $usage = TokenUsage::fromApi($object['usage']);
        $cost = $this->calculator->providerCost($usage, $rates);
        $price = $this->calculator->userPrice($cost, $generation->markup_bps);

        $generation->fill([
            'input_text_tokens' => $usage->inputText,
            'input_image_tokens' => $usage->inputImage,
            'output_tokens' => $usage->output,
            'reasoning_tokens' => $usage->reasoning,
            'provider_cost_nano' => $cost,
            'price_nano' => $price,
            'image_url' => $object['image_url'] ?? null,
            'image_url_expires_at' => $this->time($object['image_url_expires_at'] ?? null),
            'completed_at' => $this->time($object['completed_at'] ?? null) ?? now(),
        ]);

        $this->ledger->release($generation);
        $this->ledger->charge($generation, $price);
    }

    private function markFailed(Generation $generation, string $code, string $message, DateTimeInterface $completedAt): void
    {
        $generation->fill([
            'status' => GenerationStatus::Failed,
            'error_code' => $code,
            'error_message' => $message,
            // Failed generations are never billed by Pixelforge, and never by us.
            'provider_cost_nano' => 0,
            'price_nano' => 0,
            'completed_at' => $completedAt,
        ]);

        $this->ledger->release($generation);
    }

    /**
     * Facts fixed at creation. Filled from whichever message reaches us first,
     * including a webhook that beats the create response.
     *
     * @param  array<string, mixed>  $object
     */
    private function fillProviderDetails(Generation $generation, array $object): void
    {
        $generation->provider_id ??= $object['id'] ?? null;
        $generation->provider_created_at ??= $this->time($object['created_at'] ?? null);

        if ($generation->rate_input_text_nano === null && is_array($object['rates'] ?? null)) {
            $rates = Rates::fromApi($object['rates']);
            $generation->fill([
                'rate_input_text_nano' => $rates->inputText,
                'rate_input_image_nano' => $rates->inputImage,
                'rate_output_nano' => $rates->output,
                'rate_reasoning_nano' => $rates->reasoning,
            ]);
        }
    }

    private function time(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value)->utc() : null;
    }
}
