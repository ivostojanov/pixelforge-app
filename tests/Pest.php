<?php

use App\Models\User;
use App\Pixelforge\WebhookSignature;
use App\Services\CreditLedger;
use App\Support\Nanodollars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

const TEST_WEBHOOK_SECRET = 'whsec_test_secret';

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function () {
        config([
            'services.pixelforge.base_url' => 'https://pixelforge.test/v1',
            'services.pixelforge.api_key' => 'pf_test_key',
            'services.pixelforge.webhook_secret' => TEST_WEBHOOK_SECRET,
        ]);

        Http::preventStrayRequests();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(pricingPayload())]);
    })
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/**
 * GET /v1/pricing, as documented.
 *
 * @return array<string, mixed>
 */
function pricingPayload(): array
{
    return [
        'object' => 'pricing',
        'currency' => 'usd',
        'unit' => 'per_1m_tokens',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'tokens' => [
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => [
                'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
            ],
            'reasoning' => [
                'low' => ['min' => 0, 'max' => 500],
                'medium' => ['min' => 200, 'max' => 2000],
                'high' => ['min' => 1000, 'max' => 8000],
            ],
        ],
    ];
}

/**
 * A Pixelforge generation object in the given status.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function generationObject(string $status = 'queued', array $overrides = []): array
{
    $object = [
        'id' => 'gen_test',
        'object' => 'generation',
        'status' => $status,
        'prompt' => 'A lighthouse on a cliff at dawn, oil painting',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
        'metadata' => [],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => pricingPayload()['rates'],
        'error' => null,
        'created_at' => '2026-11-04T14:03:11Z',
        'started_at' => in_array($status, ['processing', 'succeeded', 'failed']) ? '2026-11-04T14:03:13Z' : null,
        'completed_at' => in_array($status, ['succeeded', 'failed']) ? '2026-11-04T14:03:29Z' : null,
    ];

    if ($status === 'succeeded') {
        $object['image_url'] = 'https://pixelforge.test/images/gen_test.png?signature=abc';
        $object['image_url_expires_at'] = now()->addDay()->toIso8601ZuluString();
        $object['usage'] = [
            'input_text_tokens' => 11,
            'input_image_tokens' => 0,
            'output_tokens' => 1100,
            'reasoning_tokens' => 1234,
            'total_tokens' => 2345,
        ];
    }

    if ($status === 'failed') {
        $object['error'] = ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'];
    }

    return array_replace($object, $overrides);
}

/**
 * @param  array<string, mixed>  $object
 * @return array<string, mixed>
 */
function webhookEvent(array $object, ?string $eventId = null): array
{
    return [
        'id' => $eventId ?? 'evt_' . Str::ulid(),
        'object' => 'event',
        'type' => 'generation.' . $object['status'],
        'created_at' => '2026-11-04T14:03:29Z',
        'data' => ['object' => $object],
    ];
}

/**
 * POST a correctly signed webhook (or a tampered one, via $signatureHeader).
 *
 * @param  array<string, mixed>  $event
 */
function postWebhook(array $event, ?string $signatureHeader = null): TestResponse
{
    $body = json_encode($event);
    $signatureHeader ??= WebhookSignature::header($body, time(), TEST_WEBHOOK_SECRET);

    return test()->call('POST', '/webhooks/pixelforge', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => $signatureHeader,
        'HTTP_PIXELFORGE_EVENT_ID' => $event['id'],
    ], content: $body);
}

function userWithCredits(int $dollars = 10): User
{
    $user = User::factory()->create();
    app(CreditLedger::class)->purchase($user, Nanodollars::fromDollars($dollars));

    return $user->refresh();
}

/**
 * The cached balance must always equal the sum of the ledger.
 */
function expectLedgerConsistent(User $user): void
{
    $user->refresh();
    expect($user->credit_balance_nano)->toBe((int) $user->creditTransactions()->sum('amount_nano'));
}
