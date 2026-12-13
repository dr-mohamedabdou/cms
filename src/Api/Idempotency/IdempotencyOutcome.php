<?php

declare(strict_types=1);

namespace Cms\Api\Idempotency;

/**
 * What IdempotencyStore::begin() found for a key.
 *
 * @internal
 */
enum IdempotencyOutcome
{
    /** First use: run the request, then complete() or forget() the record. */
    case Started;
    /** The same request already finished: send the stored response. */
    case Replay;
    /** The key was used for a different request: 422. */
    case Mismatch;
    /** The first request with this key is still running: 409. */
    case InFlight;
}
