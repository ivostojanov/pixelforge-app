<?php

namespace App\Enums;

/**
 * Pixelforge's lifecycle (queued -> processing -> succeeded | failed), plus our
 * own "pending" for a generation we haven't got Pixelforge to accept yet.
 *
 * Status only ever moves forward by rank, and succeeded/failed are final. That
 * one rule is what makes duplicate and out-of-order updates harmless.
 */
enum GenerationStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    public function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed => 3,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    public function canMoveTo(self $next): bool
    {
        return ! $this->isFinal() && $next->rank() > $this->rank();
    }

    /** @return list<self> */
    public static function inFlight(): array
    {
        return [self::Pending, self::Queued, self::Processing];
    }
}
