<?php

declare(strict_types=1);

namespace Cms\Http\Exception;

final class MethodNotAllowedHttpException extends HttpException
{
    /**
     * @param list<string> $allowedMethods
     */
    public function __construct(private readonly array $allowedMethods, ?\Throwable $previous = null)
    {
        parent::__construct(
            405,
            'The request method is not supported for this resource.',
            ['Allow' => implode(', ', $allowedMethods)],
            $previous,
        );
    }

    /**
     * @return list<string>
     */
    public function allowedMethods(): array
    {
        return $this->allowedMethods;
    }
}
