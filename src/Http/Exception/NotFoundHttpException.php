<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

final class NotFoundHttpException extends HttpException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $publicMessage = 'The requested resource was not found.', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(404, $publicMessage, $headers, $previous);
    }
}
