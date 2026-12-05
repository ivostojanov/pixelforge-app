<?php

namespace App\Http\Controllers\Webhooks;

use App\Pixelforge\InvalidWebhookSignature;
use App\Pixelforge\WebhookSignature;
use App\Services\WebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /webhooks/pixelforge. Registered without the web middleware group
 * (no session, no CSRF), see routes/webhooks.php.
 *
 * The work done here is a few indexed queries in one transaction, so it is
 * applied inline: that keeps "event recorded" and "event applied" atomic and
 * answers well inside Pixelforge's 10 second limit.
 */
class PixelforgeWebhookController
{
    public function __invoke(Request $request, WebhookSignature $signature, WebhookProcessor $processor): JsonResponse
    {
        // Verify the raw bytes, before any JSON decoding.
        $payload = $request->getContent();

        try {
            $signature->verify($payload, $request->header('Pixelforge-Signature'));
        } catch (InvalidWebhookSignature $e) {
            Log::warning('Rejected Pixelforge webhook: ' . $e->getMessage());

            return response()->json(['error' => 'invalid_signature'], 400);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response()->json(['error' => 'invalid_payload'], 400);
        }

        $outcome = $processor->process($event);

        Log::info('Pixelforge webhook', ['event' => $event['id'], 'type' => $event['type'], 'outcome' => $outcome]);

        return response()->json(['received' => true, 'outcome' => $outcome]);
    }
}
