<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Cms\Foundation\Config\Config;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Baseline security headers (SECURITY.md §6). Headers already set by a handler
 * are left untouched. A nonce-based Content-Security-Policy for the admin arrives
 * with the admin shell (Phase 5); a conservative default is configurable now.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Config $config) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => $this->config->string('security.headers.referrer_policy', 'strict-origin-when-cross-origin'),
            'X-Frame-Options' => 'SAMEORIGIN',
            'Permissions-Policy' => $this->config->string('security.headers.permissions_policy', 'camera=(), microphone=(), geolocation=(), payment=()'),
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];

        $csp = $this->config->string('security.headers.content_security_policy');
        if ($csp !== '') {
            $headers['Content-Security-Policy'] = $csp;
        }

        $hstsMaxAge = $this->config->int('security.headers.hsts_max_age');
        if ($hstsMaxAge > 0 && $request->getUri()->getScheme() === 'https') {
            $headers['Strict-Transport-Security'] = 'max-age=' . $hstsMaxAge
                . ($this->config->bool('security.headers.hsts_include_subdomains') ? '; includeSubDomains' : '');
        }

        foreach ($headers as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response;
    }
}
