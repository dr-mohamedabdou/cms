<?php

declare(strict_types=1);

namespace Cms\View;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\View\ViewContextInterface;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\I18n\LocaleFormatterFactory;
use Cms\I18n\LocalizedTranslator;
use Cms\Session\CsrfMiddleware;
use Cms\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * Renders the core's server-side pages (sign-in, account and admin screens):
 * chooses the UI language, adds the shared template variables and sends a
 * strict, nonce-based Content-Security-Policy (ADR-024).
 */
final readonly class PageRenderer
{
    public const string SESSION_LOCALE = 'locale';

    /**
     * @param list<ViewContextInterface> $contexts
     */
    public function __construct(
        private Environment $twig,
        private Responses $responses,
        private TranslatorInterface $translator,
        private SiteContext $site,
        private LocaleFormatterFactory $formatters,
        private array $contexts = [],
    ) {}

    /**
     * The UI language: a signed-in user's preference; otherwise ?lang=
     * (remembered in the session), the session, the browser, then the site
     * default. Always a language with an admin catalog.
     */
    public function locale(ServerRequestInterface $request): string
    {
        $available = $this->translator->available();
        $preference = $request->getAttribute(RequestAttribute::LOCALE_PREFERENCE);
        if (is_string($preference) && in_array($preference, $available, true)) {
            return $preference;
        }
        $session = $request->getAttribute(RequestAttribute::SESSION);
        $query = $request->getQueryParams()['lang'] ?? null;
        if (is_string($query) && in_array($query, $available, true)) {
            if ($session instanceof Session) {
                $session->set(self::SESSION_LOCALE, $query);
            }

            return $query;
        }
        $stored = $session instanceof Session ? $session->get(self::SESSION_LOCALE) : null;
        if (is_string($stored) && in_array($stored, $available, true)) {
            return $stored;
        }
        foreach (explode(',', strtolower($request->getHeaderLine('Accept-Language'))) as $part) {
            $code = substr(trim(explode(';', $part)[0]), 0, 2);
            if (in_array($code, $available, true)) {
                return $code;
            }
        }

        return in_array($this->site->defaultLanguage, $available, true) ? $this->site->defaultLanguage : ($available[0] ?? 'en');
    }

    public function timezone(ServerRequestInterface $request): string
    {
        $preference = $request->getAttribute(RequestAttribute::TIMEZONE_PREFERENCE);

        return is_string($preference) && $preference !== '' ? $preference : $this->site->timezone;
    }

    /**
     * @param array<string, mixed> $context page variables; they override the shared ones
     */
    public function render(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        $locale = $this->locale($request);
        $session = $request->getAttribute(RequestAttribute::SESSION);
        $nonce = base64_encode(random_bytes(18));
        $formatter = $this->formatters->for($locale, $this->timezone($request));

        $shared = [
            'i18n' => new LocalizedTranslator($this->translator, $locale, $formatter->icuLocale),
            'fmt' => $formatter,
            'base_path' => BasePath::fromRequest($request),
            'current_path' => BasePath::routePath($request),
            'ui_languages' => $this->translator->available(),
            'site_name' => $this->site->name,
            'csrf_field' => CsrfMiddleware::FIELD,
            'csrf_token' => $session instanceof Session ? $session->csrfToken() : '',
            'csp_nonce' => $nonce,
            'user' => $request->getAttribute(RequestAttribute::USER),
            'flashes' => $session instanceof Session ? $session->pullFlashes() : [],
            'errors' => [],
            'values' => [],
            // Optional page variables (Twig runs with strict variables).
            'next' => '',
            'notice' => null,
            'sent' => false,
            'invalid' => false,
            'page_title' => null,
            'breadcrumbs' => [],
        ];
        foreach ($this->contexts as $provider) {
            $shared = $provider->context($request) + $shared;
        }

        return $this->responses->html($this->twig->render($template, $context + $shared), $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Content-Security-Policy', self::contentSecurityPolicy($nonce));
    }

    public static function contentSecurityPolicy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . $nonce . "'",
            "style-src 'self'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "object-src 'none'",
        ]);
    }
}
