<?php

namespace App\Console\Commands;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Pixelforge\PixelforgeApiException;
use App\Pixelforge\PixelforgeClient;
use App\Services\GenerationLifecycle;
use App\Services\GenerationSubmitter;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

/**
 * Safety net for missed webhooks (delivery isn't guaranteed) and for
 * submissions that never got a clear answer. Runs every minute.
 */
class SyncGenerations extends Command
{
    protected $signature = 'pixelforge:sync
        {--limit=20 : Most generations to poll per run (Pixelforge allows 60 requests a minute per account)}
        {--stale=60 : Poll a queued/processing generation after this many seconds without news}';

    protected $description = 'Poll Pixelforge for generations stuck in queued or processing, and retry stalled submissions';

    public function handle(PixelforgeClient $client, GenerationLifecycle $lifecycle, GenerationSubmitter $submitter): int
    {
        $polled = $this->pollStuck($client, $lifecycle);
        $resubmitted = $this->retryStalledSubmissions($submitter);

        $this->info("Polled {$polled} generation(s), retried {$resubmitted} submission(s).");

        return self::SUCCESS;
    }

    private function pollStuck(PixelforgeClient $client, GenerationLifecycle $lifecycle): int
    {
        $stuck = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('provider_id')
            ->where('last_checked_at', '<', now()->subSeconds((int) $this->option('stale')))
            ->orderBy('last_checked_at')
            ->limit((int) $this->option('limit'))
            ->get();

        $polled = 0;

        foreach ($stuck as $generation) {
            try {
                $lifecycle->apply($generation, $client->getGeneration($generation->provider_id));
                $polled++;
            } catch (PixelforgeApiException $e) {
                if ($e->status === 429) {
                    $this->warn('Rate limited by Pixelforge; stopping until the next run.');
                    break;
                }

                report($e);
                $generation->update(['last_checked_at' => now()]);
            } catch (ConnectionException $e) {
                report($e);
                break;
            }
        }

        return $polled;
    }

    /**
     * Pending generations whose last attempt was a while ago: the queued retry
     * was lost, the queue isn't running, or quick retries ran out after an
     * uncertain answer. Resubmitting reuses the Idempotency-Key, so it is safe.
     */
    private function retryStalledSubmissions(GenerationSubmitter $submitter): int
    {
        $stalled = Generation::query()
            ->where('status', GenerationStatus::Pending)
            ->where(fn ($query) => $query
                ->where('last_submit_attempt_at', '<', now()->subMinutes(5))
                ->orWhere(fn ($query) => $query
                    ->whereNull('last_submit_attempt_at')
                    ->where('created_at', '<', now()->subMinutes(5))))
            ->orderBy('created_at')
            ->limit(5)
            ->get();

        foreach ($stalled as $generation) {
            $submitter->attempt($generation);
        }

        return $stalled->count();
    }
}
