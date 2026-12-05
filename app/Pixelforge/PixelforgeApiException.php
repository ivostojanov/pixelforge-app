<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Pixelforge answered with an error. Every error has the same shape:
 * { "error": { "type", "code", "message", "param"?, "errors"? } }.
 */
class PixelforgeApiException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $errorType,
        string $message,
        public readonly ?string $param = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error') ?? [];
        $retryAfter = $response->header('Retry-After');

        return new self(
            status: $response->status(),
            errorCode: (string) ($error['code'] ?? 'http_' . $response->status()),
            errorType: (string) ($error['type'] ?? 'unknown'),
            message: (string) ($error['message'] ?? "Pixelforge returned HTTP {$response->status()}."),
            param: $error['param'] ?? null,
            errors: $error['errors'] ?? [],
            retryAfter: is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null,
        );
    }

    /**
     * Rate limits (except the daily quota, which won't clear for hours) and
     * overloads are temporary: try again after Retry-After.
     */
    public function isRetryable(): bool
    {
        return ($this->status === 429 && $this->errorCode !== 'daily_limit_exceeded')
            || $this->status === 503;
    }

    /**
     * Pixelforge documents that 4xx responses and 503 overloaded create nothing.
     * Any other 5xx might have created the generation before failing.
     */
    public function nothingWasCreated(): bool
    {
        return $this->status < 500 || $this->status === 503;
    }
}
