<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Auth\User\User;
use Cms\Content\ContentPermissions;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\I18n\LanguageRepository;
use Cms\Routing\LanguageUrls;
use Cms\Routing\UrlGenerator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Renders public pages with the active theme (ADR-027), or with the core's
 * own templates when no valid theme is active. Sends the frontend CSP with a
 * fresh nonce for scripts and styles.
 */
final readonly class ThemeRenderer
{
    /** Set on responses the page cache may store; the cache removes it. */
    public const string CACHEABLE_HEADER = 'X-Cms-Cacheable';

    public function __construct(
        private ThemeRegistry $themes,
        private ThemeEnvironmentFactory $environments,
        private AssetPublisher $assets,
        private ThemeSettingsService $settings,
        private RenderContext $context,
        private Responses $responses,
        private SiteContext $site,
        private LanguageUrls $languages,
        private LanguageRepository $languageRepository,
        private UrlGenerator $urls,
        private AuthorizerInterface $authorizer,
        private LoggerInterface $logger,
    ) {}

    /**
     * Starts a page in a language and returns its context, which the caller
     * fills in (title, canonical URL, alternates) before render().
     */
    public function begin(ServerRequestInterface $request, string $language): RenderContext
    {
        $c = $this->context;
        $c->language = $this->languages->language($language) ?? $this->languageRepository->find($language) ?? $this->languages->language($this->site->defaultLanguage);
        $c->theme = $this->themes->active();
        $c->basePath = BasePath::fromRequest($request);
        $c->nonce = base64_encode(random_bytes(18));
        $c->path = BasePath::routePath($request);
        $user = $request->getAttribute(RequestAttribute::USER);
        $c->user = $user instanceof User ? $user : null;
        $c->staff = $c->user !== null && $this->authorizer->isAllowed(ContentPermissions::VIEW);
        $c->item = null;
        $c->title = '';
        $c->description = '';
        $c->canonical = null;
        $c->noindex = false;
        $c->alternates = [];

        return $c;
    }

    public function context(): RenderContext
    {
        return $this->context;
    }

    /**
     * @param list<string> $candidates template names, most specific first (TemplateResolver)
     * @param array<string, mixed> $variables
     * @param bool $cacheable whether the page cache may store the response
     */
    public function render(array $candidates, array $variables, int $status = 200, bool $cacheable = false): ResponseInterface
    {
        $c = $this->context;
        $chain = $c->theme;
        if ($chain !== null) {
            try {
                $this->assets->publish($chain);
            } catch (\Throwable $e) {
                $this->logger->error('The theme assets could not be published.', ['theme' => $chain->slug(), 'exception' => $e]);
            }
        }
        try {
            [$html, $template] = $this->renderWith($chain, $candidates, $variables, $status);
        } catch (\Twig\Error\Error $e) {
            if ($chain === null) {
                throw $e;
            }
            // A broken theme template must not take the site down: log it and use the core templates.
            $this->logger->error('A theme template failed; the core templates were used.', ['theme' => $chain->slug(), 'exception' => $e]);
            $c->theme = null;
            [$html, $template] = $this->renderWith(null, $candidates, $variables, $status);
            $cacheable = false;
        }

        $response = $this->responses->html($html, $status)
            ->withHeader('Content-Language', $c->languageCode())
            ->withHeader('Content-Security-Policy', self::contentSecurityPolicy($c->nonce))
            ->withHeader('Cache-Control', $cacheable ? 'no-cache' : 'private, no-store');

        return $cacheable ? $response->withHeader(self::CACHEABLE_HEADER, $c->nonce) : $response;
    }

    /**
     * @param list<string> $candidates
     * @param array<string, mixed> $variables
     *
     * @return array{0: string, 1: string} the HTML and the template used
     */
    private function renderWith(?ThemeChain $chain, array $candidates, array $variables, int $status): array
    {
        $c = $this->context;
        $twig = $this->environments->for($chain);
        $template = TemplateResolver::pick($twig, $candidates);
        $language = $c->language;
        $code = $c->languageCode();

        $html = $twig->render($template, $variables + [
            'site' => [
                'name' => $this->site->name,
                'base_url' => $this->site->baseUrl,
                'home_url' => $c->basePath . $this->urls->home($code),
                'language' => [
                    'code' => $code,
                    'locale' => $language->locale ?? $code,
                    'dir' => $language->direction ?? 'ltr',
                    'name' => $language->nativeName ?? $code,
                ],
            ],
            'theme' => [
                'slug' => $chain?->slug(),
                'version' => $chain?->theme()->version,
                'settings' => $chain === null ? [] : $this->settings->values($chain),
            ],
            'page' => [
                'title' => $c->title,
                'path' => $c->path,
                'status' => $status,
            ],
            'user' => $c->user === null ? null : ['name' => $c->user->displayName],
            'base_path' => $c->basePath,
            'csp_nonce' => $c->nonce,
            'template' => substr($template, 0, -strlen('.html.twig')),
        ]);

        return [$html, $template];
    }

    public static function contentSecurityPolicy(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . $nonce . "'",
            "style-src 'self' 'nonce-" . $nonce . "'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            'frame-src https://www.youtube-nocookie.com https://player.vimeo.com',
            "form-action 'self'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "object-src 'none'",
        ]);
    }
}
