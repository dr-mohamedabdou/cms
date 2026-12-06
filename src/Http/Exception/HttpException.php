<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

/**
 * An exception that maps to an HTTP status. Its message is considered safe to show
 * to clients; never put internal details in it.
 */
class HttpException extends \RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly int $statusCode,
        string $publicMessage = '',
        private readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        if ($statusCode < 400 || $statusCode > 599) {
            throw new \InvalidArgumentException('HTTP exceptions must use a 4xx or 5xx status.');
        }
        parent::__construct($publicMessage, 0, $previous);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }
}
