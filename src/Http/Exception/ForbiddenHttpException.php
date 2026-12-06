<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

final class ForbiddenHttpException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $publicMessage = 'You do not have permission to access this resource.', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(403, $publicMessage, $headers, $previous);
    }
}
