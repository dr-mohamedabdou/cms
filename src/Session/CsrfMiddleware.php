<?php

declare(strict_types=1);

namespace Cms\Session;

use Cms\Http\Exception\HttpException;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Synchronizer-token CSRF protection for every state-changing request outside
 * /api (SECURITY.md §5). The token comes from the "_csrf" form field or the
 * X-CSRF-Token header and must match the session's token.
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    public const string FIELD = '_csrf';
    public const string HEADER = 'X-CSRF-Token';
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array($request->getMethod(), self::SAFE_METHODS, true) || SessionMiddleware::isApi($request)) {
            return $handler->handle($request);
        }

        $session = $request->getAttribute(RequestAttribute::SESSION);
        $expected = $session instanceof Session ? $session->get(Session::CSRF_KEY) : null;
        $body = $request->getParsedBody();
        $given = is_array($body) && is_string($body[self::FIELD] ?? null) ? $body[self::FIELD] : $request->getHeaderLine(self::HEADER);

        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $given)) {
            throw new HttpException(419, 'The page has expired or the form was not submitted from this site. Reload the page and try again.');
        }

        return $handler->handle($request);
    }
}
