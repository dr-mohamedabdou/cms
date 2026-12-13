<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

/**
 * Why a signed request was refused. The reason is logged, never sent: the
 * caller only learns that the request was not accepted.
 *
 * @internal
 */
final class VerificationFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Management request refused: ' . $reason);
    }
}
