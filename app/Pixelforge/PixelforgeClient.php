<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Thin HTTP client for the Pixelforge API. It makes exactly one request per
 * call and never retries on its own: retry policy lives with the callers,
 * which know whether a retry is safe and how long they can wait.
 *
 * Throws PixelforgeApiException for error responses and
 * Illuminate\Http\Client\ConnectionException when we got no answer at all.
 */
class PixelforgeClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly int $timeoutSeconds = 15,
    ) {
    }

    /**
     * POST /v1/generations. Returns the generation object (202 Accepted).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws PixelforgeApiException
     * @throws ConnectionException
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        return $this->send(fn (PendingRequest $http) => $http
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('generations', $params));
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PixelforgeApiException
     * @throws ConnectionException
     */
    public function getGeneration(string $id): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('generations/' . rawurlencode($id)));
    }

    /**
     * GET /v1/pricing (no authentication needed).
     *
     * @return array<string, mixed>
     */
    public function pricing(): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('pricing'));
    }

    /**
     * GET /v1/usage for this API key, per UTC completion day.
     *
     * @return array<string, mixed>
     */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function send(callable $request): array
    {
        $http = Http::baseUrl(rtrim($this->baseUrl, '/') . '/')
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout($this->timeoutSeconds)
            ->withUserAgent('pixelforge-app/1.0');

        if ($this->apiKey) {
            $http = $http->withToken($this->apiKey);
        }

        $response = $request($http);

        if ($response->failed()) {
            throw PixelforgeApiException::fromResponse($response);
        }

        return $response->json();
    }
}
