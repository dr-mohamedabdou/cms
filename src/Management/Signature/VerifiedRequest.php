<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

use Cms\Management\Peer;

/**
 * A request whose signature was verified, from an active peer.
 *
 * @internal
 */
final readonly class VerifiedRequest
{
    public function __construct(public Peer $peer, public string $nonce) {}
}
