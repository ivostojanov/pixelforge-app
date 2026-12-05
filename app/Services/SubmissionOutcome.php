<?php

namespace App\Services;

enum SubmissionOutcome
{
    /** Pixelforge accepted it (or had already accepted it under this Idempotency-Key). */
    case Accepted;

    /** Pixelforge refused it for good. The generation is failed and free. */
    case Rejected;

    /** A temporary problem. It will be retried with the same Idempotency-Key. */
    case WillRetry;

    /** The generation was already past submission; nothing to do. */
    case AlreadySubmitted;
}
