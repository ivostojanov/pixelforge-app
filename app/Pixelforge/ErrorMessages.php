<?php

namespace App\Pixelforge;

/**
 * Turns Pixelforge error codes into messages a user can act on.
 * We store Pixelforge's raw code and message, and translate on display.
 */
final class ErrorMessages
{
    public const GAVE_UP_BUSY = 'gave_up_busy';

    public static function forUser(?string $code, ?string $providerMessage): string
    {
        $notCharged = 'You were not charged.';

        return match ($code) {
            'content_policy_violation' => "Pixelforge rejected this prompt under its content policy. Try rewording it. {$notCharged}",
            'validation_failed' => "Pixelforge couldn't accept this request: {$providerMessage} {$notCharged}",
            'invalid_api_key' => "Image generation is unavailable right now because of a problem on our side. We've been alerted. {$notCharged}",
            'daily_limit_exceeded' => "We've reached today's image generation limit. It resets at midnight UTC. {$notCharged}",
            'rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded', self::GAVE_UP_BUSY => "Pixelforge was too busy to take this generation, even after several retries. Please try again in a minute. {$notCharged}",
            'generation_failed' => "The model couldn't produce an image for this prompt. Try changing it. {$notCharged}",
            'internal_error' => "Pixelforge hit an internal error while generating. Retrying usually works. {$notCharged}",
            default => trim(($providerMessage ?: 'Something went wrong.') . ' ' . $notCharged),
        };
    }
}
