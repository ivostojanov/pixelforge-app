<?php

namespace App\Pixelforge;

/**
 * Verifies the Pixelforge-Signature header: "t=<unix ts>,v1=<hex hmac>".
 *
 * The signature is HMAC-SHA256 of "<t>.<raw body>" keyed with the webhook
 * signing secret. It must be checked against the raw bytes we received,
 * before any JSON decoding, and compared in constant time. Timestamps outside
 * the tolerance window are rejected to stop replays of captured requests.
 */
final class WebhookSignature
{
    public function __construct(
        private readonly string $secret,
        private readonly int $toleranceSeconds = 300,
    ) {
    }

    /**
     * @throws InvalidWebhookSignature
     */
    public function verify(string $payload, ?string $header, ?int $now = null): void
    {
        if ($this->secret === '') {
            throw new InvalidWebhookSignature('No webhook signing secret is configured.');
        }

        [$timestamp, $signatures] = $this->parse((string) $header);

        if ($timestamp === null || $signatures === []) {
            throw new InvalidWebhookSignature('Missing or malformed Pixelforge-Signature header.');
        }

        $now ??= time();

        if (abs($now - $timestamp) > $this->toleranceSeconds) {
            throw new InvalidWebhookSignature('Signature timestamp is outside the allowed window.');
        }

        $expected = self::sign($payload, $timestamp, $this->secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new InvalidWebhookSignature('Signature does not match.');
    }

    public static function sign(string $payload, int $timestamp, string $secret): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }

    /**
     * Header value for a payload, as Pixelforge would send it (used by tests).
     */
    public static function header(string $payload, int $timestamp, string $secret): string
    {
        return "t={$timestamp},v1=" . self::sign($payload, $timestamp, $secret);
    }

    /**
     * Accepts several v1 entries, which is how providers rotate secrets.
     *
     * @return array{0: ?int, 1: list<string>}
     */
    private function parse(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return [$timestamp, $signatures];
    }
}
