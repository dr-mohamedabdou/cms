<?php

declare(strict_types=1);

namespace Cms\Foundation;

/**
 * Correlation data for the unit of work currently executing
 * (one HTTP request or one console command). Used by logging and auditing.
 */
final class RequestContext
{
    private ?string $requestId = null;

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function setRequestId(string $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function reset(): void
    {
        $this->requestId = null;
    }
}
