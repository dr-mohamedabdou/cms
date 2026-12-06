<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\User\User;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\Session\Session;
use Cms\View\PageRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared plumbing for the sign-in and account pages: rendering (through the
 * core PageRenderer), form input and safe redirects.
 *
 * @internal
 */
final readonly class AuthPage
{
    public const string SESSION_LOCALE = PageRenderer::SESSION_LOCALE;

    public function __construct(
        private PageRenderer $renderer,
        private Responses $responses,
    ) {}

    public function locale(ServerRequestInterface $request): string
    {
        return $this->renderer->locale($request);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function render(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        return $this->renderer->render($request, $template, $context, $status);
    }

    /**
     * Redirects to a path inside the application (prefixed with the base path).
     */
    public function redirect(ServerRequestInterface $request, string $path): ResponseInterface
    {
        return $this->responses->redirect(BasePath::fromRequest($request) . $path, 303);
    }

    public function session(ServerRequestInterface $request): Session
    {
        $session = $request->getAttribute(RequestAttribute::SESSION);

        return $session instanceof Session ? $session : throw new \LogicException('Account pages need the session middleware.');
    }

    public function user(ServerRequestInterface $request): User
    {
        $user = $request->getAttribute(RequestAttribute::USER);

        return $user instanceof User ? $user : throw new \LogicException('This page needs a signed-in user.');
    }

    public function input(ServerRequestInterface $request, string $field): string
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body[$field] ?? null) : null;

        return is_string($value) ? $value : '';
    }

    /**
     * The "next" target if it is a local path, otherwise $default. Prevents
     * open redirects (SECURITY.md §6).
     */
    public function next(ServerRequestInterface $request, string $default = '/admin'): string
    {
        $next = $request->getQueryParams()['next'] ?? $this->input($request, 'next');

        return is_string($next) && self::isLocalPath($next) ? $next : $default;
    }

    public static function isLocalPath(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])[^\s\\\\]*$#D', $path) === 1 && strlen($path) <= 2048 && !str_contains($path, '://');
    }
}
