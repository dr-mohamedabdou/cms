<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Assigns a ULID to every request, exposes it to logging and returns it in
 * the X-Request-Id header. Client-supplied IDs are ignored (they could be used
 * to forge log correlation).
 */
final class RequestIdMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly IdGenerator $ids,
        private readonly RequestContext $context,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $this->ids->ulid();
        $this->context->setRequestId($id);
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        $this->context->setClient(is_string($ip) ? $ip : null, $request->getHeaderLine('User-Agent'));

        return $handler
            ->handle($request->withAttribute(RequestAttribute::REQUEST_ID, $id))
            ->withHeader('X-Request-Id', $id);
    }
}
