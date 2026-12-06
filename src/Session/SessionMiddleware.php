<?php

declare(strict_types=1);

namespace Cms\Session;

use Cms\Http\RequestAttribute;
use Cms\Http\Routing\BasePath;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Starts the session (attribute cms.session) and commits it after the handler.
 * API routes are stateless and never use cookies (SECURITY.md §5).
 */
final readonly class SessionMiddleware implements MiddlewareInterface
{
    public function __construct(private SessionManager $sessions) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (self::isApi($request)) {
            return $handler->handle($request);
        }
        $session = $this->sessions->start($request);
        $response = $handler->handle($request->withAttribute(RequestAttribute::SESSION, $session));

        return $this->sessions->commit($session, $request, $response);
    }

    public static function isApi(ServerRequestInterface $request): bool
    {
        $path = BasePath::routePath($request);

        return $path === '/api' || str_starts_with($path, '/api/');
    }
}
