<?php

use App\Enums\CreditTransactionType;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Pixelforge\WebhookSignature;
use App\Services\CreditLedger;
use App\Services\GenerationLifecycle;

/**
 * A generation that Pixelforge accepted, with its max price held from the
 * user's $10 balance, exactly as the generate form leaves it.
 */
function acceptedGeneration(array $attributes = []): Generation
{
    $generation = Generation::factory()->queued()->for(userWithCredits(10))->create($attributes);
    app(CreditLedger::class)->hold($generation);

    return $generation->refresh();
}

// Usage in generationObject('succeeded'): 11 text, 0 image, 1100 output, 1234 reasoning.
// Cost: 11 x 5000 + 1100 x 40000 + 1234 x 12500 = 59_480_000 nanodollars; price x 1.25 = 74_350_000.
const SUCCEEDED_COST = 59_480_000;
const SUCCEEDED_PRICE = 74_350_000;

describe('signatures', function () {
    it('rejects unsigned requests', function () {
        $event = webhookEvent(generationObject('succeeded'));

        postWebhook($event, signatureHeader: '')->assertStatus(400);
        expect(WebhookEvent::count())->toBe(0);
    });

    it('rejects a valid signature over a different body', function () {
        acceptedGeneration();
        $event = webhookEvent(generationObject('succeeded'));
        $header = WebhookSignature::header(json_encode([...$event, 'id' => 'evt_other']), time(), TEST_WEBHOOK_SECRET);

        postWebhook($event, $header)->assertStatus(400);
        expect(Generation::first()->status)->toBe(GenerationStatus::Queued);
    });

    it('rejects replays older than five minutes', function () {
        $event = webhookEvent(generationObject('succeeded'));
        $header = WebhookSignature::header(json_encode($event), time() - 301, TEST_WEBHOOK_SECRET);

        postWebhook($event, $header)->assertStatus(400);
    });

    it('does not need a CSRF token or session', function () {
        postWebhook(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []])
            ->assertOk()
            ->assertJson(['outcome' => 'ignored']);
    });
});

it('charges a succeeded generation at usage x its stored rates + 25%', function () {
    $generation = acceptedGeneration();

    postWebhook(webhookEvent(generationObject('succeeded')))->assertOk();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Succeeded)
        ->and($generation->provider_cost_nano)->toBe(SUCCEEDED_COST)
        ->and($generation->price_nano)->toBe(SUCCEEDED_PRICE)
        ->and($generation->estimated_price_nano)->toBe(70_000_000) // the estimate is kept separately
        ->and($generation->image_url)->not->toBeNull()
        ->and($generation->completed_at->toIso8601ZuluString())->toBe('2026-11-04T14:03:29Z')
        ->and($generation->user->credit_balance_nano)->toBe(10_000_000_000 - SUCCEEDED_PRICE);

    expectLedgerConsistent($generation->user);
});

it('makes failed generations free and gives back the hold', function () {
    $generation = acceptedGeneration();

    postWebhook(webhookEvent(generationObject('processing')))->assertOk();
    postWebhook(webhookEvent(generationObject('failed')))->assertOk();

    $generation->refresh();
    expect($generation->status)->toBe(GenerationStatus::Failed)
        ->and($generation->price_nano)->toBe(0)
        ->and($generation->provider_cost_nano)->toBe(0)
        ->and($generation->error_code)->toBe('generation_failed')
        ->and($generation->user->credit_balance_nano)->toBe(10_000_000_000)
        ->and($generation->creditTransactions()->where('type', CreditTransactionType::Charge)->exists())->toBeFalse();

    expectLedgerConsistent($generation->user);
});

describe('duplicates', function () {
    it('records an event delivered twice only once', function () {
        $generation = acceptedGeneration();
        $event = webhookEvent(generationObject('succeeded'), 'evt_dup');

        postWebhook($event)->assertOk()->assertJson(['outcome' => 'queued->succeeded']);
        postWebhook($event)->assertOk()->assertJson(['outcome' => 'duplicate']);
        postWebhook($event)->assertOk()->assertJson(['outcome' => 'duplicate']);

        expect(WebhookEvent::where('event_id', 'evt_dup')->count())->toBe(1)
            ->and($generation->creditTransactions()->where('type', CreditTransactionType::Charge)->count())->toBe(1)
            ->and($generation->user->fresh()->credit_balance_nano)->toBe(10_000_000_000 - SUCCEEDED_PRICE);

        expectLedgerConsistent($generation->user);
    });

    it('charges once even when two different events both say succeeded', function () {
        $generation = acceptedGeneration();

        postWebhook(webhookEvent(generationObject('succeeded'), 'evt_a'))->assertOk();
        postWebhook(webhookEvent(generationObject('succeeded'), 'evt_b'))->assertOk()->assertJson(['outcome' => 'no_change']);

        expect($generation->creditTransactions()->where('type', CreditTransactionType::Charge)->count())->toBe(1);
        expectLedgerConsistent($generation->user);
    });

    it('keeps the event unrecorded when applying it fails, so the retry is processed', function () {
        $generation = acceptedGeneration();
        $broken = generationObject('succeeded', ['usage' => null]);

        $this->withoutExceptionHandling();
        expect(fn () => postWebhook(webhookEvent($broken, 'evt_retry')))->toThrow(UnexpectedValueException::class);
        expect(WebhookEvent::where('event_id', 'evt_retry')->exists())->toBeFalse();

        postWebhook(webhookEvent(generationObject('succeeded'), 'evt_retry'))->assertOk();
        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded);
    });
});

describe('out of order', function () {
    it('never moves a succeeded generation back to processing', function () {
        $generation = acceptedGeneration();

        postWebhook(webhookEvent(generationObject('succeeded')))->assertOk();
        postWebhook(webhookEvent(generationObject('processing')))->assertOk()->assertJson(['outcome' => 'no_change']);

        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->fresh()->price_nano)->toBe(SUCCEEDED_PRICE);
    });

    it('never moves a failed generation to succeeded', function () {
        $generation = acceptedGeneration();

        postWebhook(webhookEvent(generationObject('failed')))->assertOk();
        postWebhook(webhookEvent(generationObject('succeeded')))->assertOk()->assertJson(['outcome' => 'no_change']);

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->price_nano)->toBe(0)
            ->and($generation->user->credit_balance_nano)->toBe(10_000_000_000);
    });

    it('jumps straight to succeeded when processing never arrives', function () {
        $generation = acceptedGeneration();

        postWebhook(webhookEvent(generationObject('succeeded')))->assertOk();

        expect($generation->fresh())
            ->status->toBe(GenerationStatus::Succeeded)
            ->started_at->not->toBeNull();
    });

    it('handles a webhook that arrives before the create request returned', function () {
        // We committed the pending generation, but Pixelforge's 202 hasn't come back yet,
        // so we don't know its Pixelforge id or rates. The webhook carries our uuid in metadata.
        $user = userWithCredits(10);
        $generation = Generation::factory()->for($user)->create();
        app(CreditLedger::class)->hold($generation);

        $object = generationObject('succeeded', [
            'id' => 'gen_early',
            'metadata' => ['app_generation_id' => $generation->uuid],
        ]);
        postWebhook(webhookEvent($object))->assertOk()->assertJson(['outcome' => 'pending->succeeded']);

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->provider_id)->toBe('gen_early')
            ->and($generation->rate_output_nano)->toBe(40_000_000_000)
            ->and($generation->price_nano)->toBe(SUCCEEDED_PRICE);

        // Now the create response finally lands, still saying "queued".
        app(GenerationLifecycle::class)->apply($generation, generationObject('queued', ['id' => 'gen_early']));

        expect($generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
            ->and($generation->creditTransactions()->where('type', CreditTransactionType::Charge)->count())->toBe(1);
        expectLedgerConsistent($user);
    });
});

it('acknowledges events for generations it does not know', function () {
    postWebhook(webhookEvent(generationObject('succeeded', ['id' => 'gen_unknown'])))
        ->assertOk()
        ->assertJson(['outcome' => 'unknown_generation']);
});
