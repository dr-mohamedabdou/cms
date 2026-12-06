<?php

declare(strict_types=1);

namespace Cms\Http\Csrf;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Double-submit CSRF token for forms served before sessions exist (the installer,
 * ADR-022): a random cookie plus the same value in a hidden "_csrf" field.
 * SameSite=Strict and the __Host- prefix (over HTTPS) stop cross-site forgery and
 * cookie injection from sibling subdomains. Session-bound tokens replace it in Phase 4.
 */
final class DoubleSubmitCsrf
{
    public const string FIELD = '_csrf';

    public function token(ServerRequestInterface $request): string
    {
        $existing = $request->getCookieParams()[self::cookieName($request)] ?? null;

        return is_string($existing) && preg_match('/^[a-f0-9]{64}$/', $existing) === 1 ? $existing : bin2hex(random_bytes(32));
    }

    public function withCookie(ResponseInterface $response, ServerRequestInterface $request, string $token): ResponseInterface
    {
        $secure = self::isHttps($request);

        return $response->withAddedHeader('Set-Cookie', sprintf(
            '%s=%s; Path=/; HttpOnly; SameSite=Strict%s',
            self::cookieName($request),
            $token,
            $secure ? '; Secure' : '',
        ));
    }

    public function isValid(ServerRequestInterface $request): bool
    {
        $cookie = $request->getCookieParams()[self::cookieName($request)] ?? null;
        $body = $request->getParsedBody();
        $field = is_array($body) ? ($body[self::FIELD] ?? null) : null;

        return is_string($cookie) && is_string($field) && strlen($cookie) === 64 && hash_equals($cookie, $field);
    }

    private static function cookieName(ServerRequestInterface $request): string
    {
        return self::isHttps($request) ? '__Host-cms_csrf' : 'cms_csrf';
    }

    private static function isHttps(ServerRequestInterface $request): bool
    {
        return $request->getUri()->getScheme() === 'https';
    }
}
