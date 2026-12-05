<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Services\GenerationSubmitter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const PROMPT = 'A lighthouse on a cliff at dawn, oil painting'; // 45 characters

function generate(array $overrides = []): TestResponse
{
    return test()->post('/generations', [
        'prompt' => PROMPT,
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
        ...$overrides,
    ]);
}

function pixelforgeError(int $status, string $type, string $code, string $message, array $headers = [], array $extra = []): array
{
    return [
        'body' => ['error' => ['type' => $type, 'code' => $code, 'message' => $message, ...$extra]],
        'status' => $status,
        'headers' => $headers,
    ];
}

function fakeCreate(array ...$responses): void
{
    $sequence = Http::sequence();
    foreach ($responses as $response) {
        $sequence->push($response['body'], $response['status'], $response['headers'] ?? []);
    }
    Http::fake(['pixelforge.test/v1/generations' => $sequence]);
}

function accepted(array $overrides = []): array
{
    return ['body' => generationObject('queued', $overrides), 'status' => 202];
}

beforeEach(function () {
    $this->user = userWithCredits(10);
    $this->actingAs($this->user);
});

it('shows the estimated price before submitting', function () {
    $this->getJson('/generate/estimate?prompt_length=45&size=1024x1024&quality=medium&reference_images=0')
        ->assertOk()
        ->assertJson([
            'expected_price' => '$0.0722625',
            'max_price' => '$0.0863375',
            'can_afford' => true,
            'balance' => '$10.00',
        ]);
});

it('submits with an Idempotency-Key and our id in metadata', function () {
    fakeCreate(accepted());

    generate(['reference_images' => ['https://example.com/style.png', '']])
        ->assertRedirect(route('generations.index'));

    $generation = Generation::sole();
    expect($generation->status)->toBe(GenerationStatus::Queued)
        ->and($generation->provider_id)->toBe('gen_test')
        ->and($generation->rate_output_nano)->toBe(40_000_000_000)
        ->and($generation->reference_images)->toBe(['https://example.com/style.png'])
        // 1 reference image adds 765 tokens at $10/1M.
        ->and($generation->estimated_price_nano)->toBe(81_825_000)
        ->and($generation->max_price_nano)->toBe(95_900_000);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://pixelforge.test/v1/generations'
        && $request->hasHeader('Idempotency-Key', $generation->uuid)
        && $request->hasHeader('Authorization', 'Bearer pf_test_key')
        && $request['metadata'] === ['app_generation_id' => $generation->uuid]
        && $request['reference_images'] === ['https://example.com/style.png']);

    // The maximum price is held until the generation is final.
    expect($this->user->fresh()->credit_balance_nano)->toBe(10_000_000_000 - 95_900_000);
    expectLedgerConsistent($this->user);
});

it('validates like Pixelforge does before calling it', function () {
    generate(['prompt' => '', 'size' => '999x999', 'reference_images' => array_fill(0, 5, 'https://example.com/a.png')])
        ->assertSessionHasErrors(['prompt', 'size', 'reference_images']);

    generate(['reference_images' => ['ftp://example.com/a.png']])->assertSessionHasErrors('reference_images.0');

    expect(Generation::count())->toBe(0);
});

describe('errors Pixelforge returns', function () {
    it('explains a 400 content policy rejection and charges nothing', function () {
        fakeCreate(pixelforgeError(400, 'invalid_request_error', 'content_policy_violation', 'The prompt was rejected.'));

        generate(['prompt' => 'something [blocked]'])
            ->assertSessionHasErrors(['submission' => 'Pixelforge rejected this prompt under its content policy. Try rewording it. You were not charged.']);

        $generation = Generation::sole();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->price_nano)->toBe(0)
            ->and($this->user->fresh()->credit_balance_nano)->toBe(10_000_000_000);
        Http::assertSentCount(2); // pricing + one create, no retry
        expectLedgerConsistent($this->user);
    });

    it('explains a 401 without leaking details and charges nothing', function () {
        fakeCreate(pixelforgeError(401, 'authentication_error', 'invalid_api_key', 'Invalid API key.'));

        generate()->assertSessionHasErrors(['submission' => 'Image generation is unavailable right now because of a problem on our side. We\'ve been alerted. You were not charged.']);

        expect(Generation::sole()->status)->toBe(GenerationStatus::Failed)
            ->and($this->user->fresh()->credit_balance_nano)->toBe(10_000_000_000);
    });

    it('explains a 422 with Pixelforge\'s own message', function () {
        fakeCreate(pixelforgeError(422, 'invalid_request_error', 'validation_failed', 'The selected size is invalid.', extra: ['param' => 'size']));

        generate()->assertSessionHasErrors(['submission' => 'Pixelforge couldn\'t accept this request: The selected size is invalid. You were not charged.']);
        expect(Generation::sole()->status)->toBe(GenerationStatus::Failed);
    });

    it('does not retry the daily quota', function () {
        Queue::fake();
        fakeCreate(pixelforgeError(429, 'rate_limit_error', 'daily_limit_exceeded', 'Daily quota used up.'));

        generate()->assertSessionHasErrors('submission');
        Queue::assertNothingPushed();
    });
});

describe('retries', function () {
    it('retries 429 after Retry-After with the same Idempotency-Key', function () {
        Queue::fake();
        fakeCreate(
            pixelforgeError(429, 'rate_limit_error', 'concurrency_limit_exceeded', 'Too many.', ['Retry-After' => '5']),
            accepted(),
        );

        generate()->assertRedirect(route('generations.index'))->assertSessionHas('status');

        $generation = Generation::sole();
        expect($generation->status)->toBe(GenerationStatus::Pending);
        Queue::assertPushed(SubmitGeneration::class, function (SubmitGeneration $job) use ($generation) {
            // Honours Retry-After: 5 (our own backoff after one attempt would only be 1s).
            return $job->generationId === $generation->id
                && abs(now()->addSeconds(5)->diffInSeconds($job->delay)) <= 1;
        });

        // The queued retry succeeds, reusing the key.
        (new SubmitGeneration($generation->id))->handle(app(GenerationSubmitter::class));

        expect($generation->fresh()->status)->toBe(GenerationStatus::Queued);
        $keys = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/generations'))
            ->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0])->unique()->values();
        expect($keys->all())->toBe([$generation->uuid]);
    });

    it('retries 503 overloaded', function () {
        Queue::fake();
        fakeCreate(pixelforgeError(503, 'api_error', 'overloaded', 'Overloaded.', ['Retry-After' => '2']));

        generate()->assertRedirect(route('generations.index'));
        Queue::assertPushed(SubmitGeneration::class);
    });

    it('backs off further each time, capped, but never sooner than Retry-After', function () {
        expect(collect(range(1, 9))->map(fn ($attempt) => GenerationSubmitter::retryDelay($attempt, null))->all())
            ->toBe([1, 2, 4, 8, 16, 32, 60, 60, 60])
            ->and(GenerationSubmitter::retryDelay(1, 5))->toBe(5)
            ->and(GenerationSubmitter::retryDelay(7, 5))->toBe(60)
            ->and(GenerationSubmitter::retryDelay(7, 90))->toBe(90);
    });

    it('gives up after a capped number of attempts and charges nothing', function () {
        Queue::fake();
        $overloaded = pixelforgeError(503, 'api_error', 'overloaded', 'Overloaded.', ['Retry-After' => '2']);
        fakeCreate(...array_fill(0, GenerationSubmitter::MAX_ATTEMPTS, $overloaded));

        generate();
        $generation = Generation::sole();
        for ($i = 1; $i < GenerationSubmitter::MAX_ATTEMPTS; $i++) {
            (new SubmitGeneration($generation->id))->handle(app(GenerationSubmitter::class));
        }

        $generation->refresh();
        expect($generation->status)->toBe(GenerationStatus::Failed)
            ->and($generation->submit_attempts)->toBe(GenerationSubmitter::MAX_ATTEMPTS)
            ->and($generation->price_nano)->toBe(0)
            ->and($this->user->fresh()->credit_balance_nano)->toBe(10_000_000_000);
        Queue::assertPushed(SubmitGeneration::class, GenerationSubmitter::MAX_ATTEMPTS - 1);
    });

    it('never gives up as failed when an earlier attempt may have created it', function () {
        Queue::fake();
        fakeCreate(
            ['body' => 'Bad gateway', 'status' => 502],
            ...array_fill(0, GenerationSubmitter::MAX_ATTEMPTS, pixelforgeError(429, 'rate_limit_error', 'rate_limit_exceeded', 'Slow down.', ['Retry-After' => '1'])),
        );

        generate();
        $generation = Generation::sole();
        for ($i = 1; $i < GenerationSubmitter::MAX_ATTEMPTS; $i++) {
            (new SubmitGeneration($generation->id))->handle(app(GenerationSubmitter::class));
        }

        expect($generation->fresh())
            ->status->toBe(GenerationStatus::Pending)
            ->submission_uncertain->toBeTrue();
    });
});

describe('credits', function () {
    it('blocks generating when the user cannot afford the maximum price', function () {
        $poor = userWithCredits(0);
        $this->actingAs($poor);

        generate()->assertSessionHasErrors(['credits' => 'This generation can cost up to $0.0863375, but you have $0.00 of credit. Buy credits to continue.']);

        expect(Generation::count())->toBe(0);
        Http::assertSentCount(1); // only the pricing lookup
    });

    it('buys credits with the fake button', function () {
        $this->post('/credits', ['dollars' => 5])->assertRedirect();
        $this->post('/credits', ['dollars' => 3])->assertSessionHasErrors('dollars');

        expect($this->user->fresh()->credit_balance_nano)->toBe(15_000_000_000);
        expectLedgerConsistent($this->user);
    });
});

it('shows history with estimated and actual prices', function () {
    fakeCreate(accepted());
    generate();
    postWebhook(webhookEvent(generationObject('succeeded')))->assertOk();

    $this->get('/generations')->assertInertia(fn ($page) => $page
        ->component('generations/Index')
        ->where('generations.data.0.status', 'succeeded')
        ->where('generations.data.0.estimated_price', '$0.0722625')
        ->where('generations.data.0.max_price', '$0.0863375')
        ->where('generations.data.0.price', '$0.07435')
        ->where('generations.data.0.error', null)
        ->has('generations.data.0.image_url'));
});
