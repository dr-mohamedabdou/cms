<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Cms\Http\Error\ErrorResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ErrorHandlerMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly ErrorResponder $responder) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (\Throwable $error) {
            return $this->responder->respond($error, $request);
        }
    }
}
