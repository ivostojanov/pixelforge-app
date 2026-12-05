<?php

namespace App\Jobs;

use App\Models\Generation;
use App\Services\GenerationSubmitter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One delayed submission attempt. Retries are new delayed jobs scheduled by
 * GenerationSubmitter, and the attempt count lives on the generation, so this
 * works the same whatever the worker's --tries setting is.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $generationId)
    {
    }

    public function handle(GenerationSubmitter $submitter): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation !== null) {
            $submitter->attempt($generation);
        }
    }
}
