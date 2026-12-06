<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\User\User;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\I18n\LocalizedTranslator;
use Cms\Session\CsrfMiddleware;
use Cms\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Shared plumbing for the sign-in and account pages: language choice,
 * rendering, form input and safe redirects.
 *
 * @internal
 */
final readonly class AuthPage
{
    public const string SESSION_LOCALE = 'locale';

    public function __construct(
        private Environment $twig,
        private Responses $responses,
        private TranslatorInterface $translator,
        private SiteContext $site,
    ) {}

    /**
     * ?lang= (remembered in the session), the user's language, the browser's
     * language, then the site default; always one of the site's languages.
     */
    public function locale(ServerRequestInterface $request): string
    {
        $session = $request->getAttribute(RequestAttribute::SESSION);
        $query = $request->getQueryParams()['lang'] ?? null;
        if (is_string($query) && $this->supported($query)) {
            if ($session instanceof Session) {
                $session->set(self::SESSION_LOCALE, $query);
            }

            return $query;
        }
        $stored = $session instanceof Session ? $session->get(self::SESSION_LOCALE) : null;
        if (is_string($stored) && $this->supported($stored)) {
            return $stored;
        }
        $user = $request->getAttribute(RequestAttribute::USER);
        if ($user instanceof User && $this->supported($user->adminLocale)) {
            return $user->adminLocale;
        }
        foreach (explode(',', strtolower($request->getHeaderLine('Accept-Language'))) as $part) {
            $code = substr(trim(explode(';', $part)[0]), 0, 2);
            if ($this->supported($code)) {
                return $code;
            }
        }

        return $this->site->defaultLanguage;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function render(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        $locale = $this->locale($request);
        $session = $this->session($request);
        $html = $this->twig->render($template, $context + [
            'i18n' => new LocalizedTranslator($this->translator, $locale),
            'base_path' => BasePath::fromRequest($request),
            'current_path' => BasePath::routePath($request),
            'languages' => array_values(array_filter($this->site->languages, $this->supported(...))),
            'site_name' => $this->site->name,
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session->csrfToken(),
            'user' => $request->getAttribute(RequestAttribute::USER),
            'errors' => [],
            'values' => [],
            // Optional page variables (Twig runs with strict variables).
            'next' => '',
            'notice' => null,
            'sent' => false,
            'invalid' => false,
        ]);

        return $this->responses->html($html, $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer');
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

    private function supported(string $locale): bool
    {
        return in_array($locale, $this->site->languages, true) && $this->translator->supports($locale);
    }
}
