<?php

use App\Enums\CreditTransactionType;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\CreditLedger;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function stuckGeneration(string $providerId, string $status = 'processing', int $secondsSinceNews = 120): Generation
{
    $generation = Generation::factory()->queued($providerId)->for(userWithCredits(10))->create([
        'status' => $status,
        'last_checked_at' => now()->subSeconds($secondsSinceNews),
    ]);
    app(CreditLedger::class)->hold($generation);

    return $generation;
}

it('polls generations stuck in queued or processing and charges them once', function () {
    $stuck = stuckGeneration('gen_stuck');
    $fresh = stuckGeneration('gen_fresh', 'queued', secondsSinceNews: 5);

    Http::fake(['pixelforge.test/v1/generations/gen_stuck' => Http::response(generationObject('succeeded', ['id' => 'gen_stuck']))]);

    $this->artisan('pixelforge:sync')->assertSuccessful();

    expect($stuck->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($stuck->fresh()->price_nano)->toBe(74_350_000)
        ->and($fresh->fresh()->status)->toBe(GenerationStatus::Queued);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'gen_fresh'));

    // A late webhook for the same outcome changes nothing.
    postWebhook(webhookEvent(generationObject('succeeded', ['id' => 'gen_stuck'])))->assertJson(['outcome' => 'no_change']);
    expect($stuck->creditTransactions()->where('type', CreditTransactionType::Charge)->count())->toBe(1);
    expectLedgerConsistent($stuck->user);
});

it('records failures found by polling as free', function () {
    $stuck = stuckGeneration('gen_stuck');
    Http::fake(['pixelforge.test/v1/generations/gen_stuck' => Http::response(generationObject('failed', ['id' => 'gen_stuck']))]);

    $this->artisan('pixelforge:sync')->assertSuccessful();

    expect($stuck->fresh())->status->toBe(GenerationStatus::Failed)->price_nano->toBe(0);
    expect($stuck->user->fresh()->credit_balance_nano)->toBe(10_000_000_000);
});

it('stops polling when rate limited', function () {
    stuckGeneration('gen_a');
    stuckGeneration('gen_b');
    $rateLimited = Http::response(
        ['error' => ['type' => 'rate_limit_error', 'code' => 'rate_limit_exceeded', 'message' => 'Slow down.']],
        429,
        ['Retry-After' => '30'],
    );
    Http::fake(['pixelforge.test/v1/generations/*' => $rateLimited]);

    $this->artisan('pixelforge:sync')->assertSuccessful();

    Http::assertSentCount(1);
});

it('resubmits stalled pending generations with the same Idempotency-Key', function () {
    $generation = Generation::factory()->for(userWithCredits(10))->create([
        'submit_attempts' => 3,
        'submission_uncertain' => true,
        'last_submit_attempt_at' => now()->subMinutes(10),
    ]);
    Http::fake(['pixelforge.test/v1/generations' => Http::response(generationObject('processing', ['id' => 'gen_found']), 202, ['Idempotent-Replayed' => 'true'])]);

    $this->artisan('pixelforge:sync')->assertSuccessful();

    expect($generation->fresh())->status->toBe(GenerationStatus::Processing)->provider_id->toBe('gen_found');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Idempotency-Key', $generation->uuid));
});
