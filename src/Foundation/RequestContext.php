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
    private ?string $clientIp = null;
    private ?string $userAgent = null;

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    public function setRequestId(string $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function clientIp(): ?string
    {
        return $this->clientIp;
    }

    public function userAgent(): ?string
    {
        return $this->userAgent;
    }

    public function setClient(?string $ip, ?string $userAgent): void
    {
        $this->clientIp = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $this->userAgent = $userAgent !== null && $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null;
    }

    public function reset(): void
    {
        $this->requestId = null;
        $this->clientIp = null;
        $this->userAgent = null;
    }
}
