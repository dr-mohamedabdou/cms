<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

final class BadRequestHttpException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $publicMessage = 'The request is invalid.', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(400, $publicMessage, $headers, $previous);
    }
}
