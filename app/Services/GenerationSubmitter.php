<?php

namespace App\Services;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\ErrorMessages;
use App\Pixelforge\PixelforgeApiException;
use App\Pixelforge\PixelforgeClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Gets a pending generation accepted by Pixelforge.
 *
 * Each attempt sends the generation's uuid as the Idempotency-Key with the
 * exact same body, so retrying can never create (or bill) a second generation.
 *
 * - 202: apply the returned object (it may already be ahead of us, see GenerationLifecycle).
 * - 429 / 503: wait for Retry-After (and at least our own capped exponential
 *   backoff), then retry from a queued job. Give up after MAX_ATTEMPTS.
 * - 400 / 401 / 409 / 422 and the daily quota: final. Fail the generation for free.
 * - No answer or another 5xx: Pixelforge may have created it, so retry with the
 *   same key and never fail it as "nothing happened".
 */
class GenerationSubmitter
{
    public const MAX_ATTEMPTS = 8;

    public const MAX_BACKOFF_SECONDS = 60;

    public function __construct(
        private readonly PixelforgeClient $client,
        private readonly GenerationLifecycle $lifecycle,
    ) {
    }

    public function attempt(Generation $generation): SubmissionOutcome
    {
        $generation->refresh();

        if ($generation->status !== GenerationStatus::Pending) {
            return SubmissionOutcome::AlreadySubmitted;
        }

        $generation->increment('submit_attempts', 1, ['last_submit_attempt_at' => now()]);

        try {
            $object = $this->client->createGeneration($generation->toProviderRequest(), $generation->uuid);
        } catch (PixelforgeApiException $e) {
            return $this->handleError($generation, $e);
        } catch (ConnectionException $e) {
            return $this->handleUncertain($generation, $e);
        }

        $this->lifecycle->apply($generation, $object);

        return SubmissionOutcome::Accepted;
    }

    private function handleError(Generation $generation, PixelforgeApiException $e): SubmissionOutcome
    {
        if (! $e->nothingWasCreated()) {
            return $this->handleUncertain($generation, $e);
        }

        if ($e->errorCode === 'invalid_api_key') {
            Log::critical('Pixelforge rejected our API key.', ['generation' => $generation->uuid]);
        }

        if ($e->isRetryable()) {
            if ($generation->submit_attempts < self::MAX_ATTEMPTS) {
                return $this->scheduleRetry($generation, $e->retryAfter);
            }

            // An earlier attempt may have created it; keep it pending for the sync command.
            if ($generation->submission_uncertain) {
                return SubmissionOutcome::WillRetry;
            }

            $this->lifecycle->reject($generation, ErrorMessages::GAVE_UP_BUSY, $e->getMessage());

            return SubmissionOutcome::Rejected;
        }

        $this->lifecycle->reject($generation, $e->errorCode, $e->getMessage());

        return SubmissionOutcome::Rejected;
    }

    /**
     * We don't know whether Pixelforge created the generation. Retrying with the
     * same Idempotency-Key finds out safely: it returns the existing one if so.
     */
    private function handleUncertain(Generation $generation, \Throwable $e): SubmissionOutcome
    {
        report($e);
        $generation->update(['submission_uncertain' => true]);

        if ($generation->submit_attempts < self::MAX_ATTEMPTS) {
            return $this->scheduleRetry($generation, null);
        }

        // Out of quick retries: pixelforge:sync keeps trying every few minutes.
        return SubmissionOutcome::WillRetry;
    }

    private function scheduleRetry(Generation $generation, ?int $retryAfter): SubmissionOutcome
    {
        SubmitGeneration::dispatch($generation->id)
            ->delay(now()->addSeconds(self::retryDelay($generation->submit_attempts, $retryAfter)));

        return SubmissionOutcome::WillRetry;
    }

    /**
     * Exponential backoff (1, 2, 4, ... seconds) capped at a minute, but never
     * sooner than Pixelforge's Retry-After.
     */
    public static function retryDelay(int $attempt, ?int $retryAfter): int
    {
        $backoff = min(self::MAX_BACKOFF_SECONDS, 2 ** max(0, $attempt - 1));

        return max($retryAfter ?? 0, $backoff);
    }
}
