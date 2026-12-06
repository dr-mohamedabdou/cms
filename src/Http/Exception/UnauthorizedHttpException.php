<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

final class UnauthorizedHttpException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $publicMessage = 'Authentication is required.', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(401, $publicMessage, $headers, $previous);
    }
}
