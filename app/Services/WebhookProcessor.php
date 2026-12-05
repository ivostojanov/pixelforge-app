<?php

namespace App\Services;

use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a verified Pixelforge webhook event exactly once.
 *
 * The event row is inserted with INSERT ... ON CONFLICT DO NOTHING on a unique
 * event_id, in the same transaction as its effects. A redelivery (or a
 * concurrent duplicate, which waits on the unique index) inserts nothing and
 * is acknowledged without doing anything. If applying the event throws, the
 * transaction rolls back the event row too, Pixelforge gets a 500 and retries.
 */
class WebhookProcessor
{
    public function __construct(private readonly GenerationLifecycle $lifecycle)
    {
    }

    /**
     * @param  array<string, mixed>  $event
     * @return string What happened, for logs and the response body.
     */
    public function process(array $event): string
    {
        return DB::transaction(function () use ($event) {
            $object = $event['data']['object'] ?? null;

            $inserted = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $event['id'],
                'type' => $event['type'],
                'provider_generation_id' => is_array($object) ? ($object['id'] ?? null) : null,
                'outcome' => 'received',
                'payload' => json_encode($event),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return 'duplicate';
            }

            $outcome = $this->apply($event['type'], $object);

            WebhookEvent::query()->where('event_id', $event['id'])->update(['outcome' => $outcome]);

            return $outcome;
        });
    }

    /**
     * @param  array<string, mixed>|null  $object
     */
    private function apply(string $type, ?array $object): string
    {
        if (! str_starts_with($type, 'generation.') || ! is_array($object)) {
            return 'ignored';
        }

        $generation = $this->findGeneration($object);

        if ($generation === null) {
            Log::warning('Pixelforge webhook for an unknown generation.', ['provider_id' => $object['id'] ?? null]);

            return 'unknown_generation';
        }

        $before = $generation->status;
        $after = $this->lifecycle->apply($generation, $object)->status;

        return $before === $after ? 'no_change' : "{$before->value}->{$after->value}";
    }

    /**
     * By Pixelforge id, or by our own id in metadata when the webhook beat the
     * create response and we don't know the Pixelforge id yet.
     *
     * @param  array<string, mixed>  $object
     */
    private function findGeneration(array $object): ?Generation
    {
        $uuid = $object['metadata']['app_generation_id'] ?? null;

        return Generation::query()
            ->where(function ($query) use ($object, $uuid) {
                $query->where('provider_id', $object['id'] ?? '');

                if (is_string($uuid)) {
                    $query->orWhere('uuid', $uuid);
                }
            })
            ->first();
    }
}
