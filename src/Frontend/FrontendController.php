<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Auth\RateLimit\RateLimiter;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentReader;
use Cms\Content\Item\FieldFilter;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Events\FilterRegistry;
use Cms\Foundation\RequestContext;
use Cms\Http\Error\ErrorResponder;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\Routing\LanguageUrls;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;
use Cms\Routing\RoutingSettings;
use Cms\Routing\UrlGenerator;
use Cms\Search\SearchResults;
use Cms\Search\SearchService;
use Cms\Seo\PageSeo;
use Cms\Seo\Redirect\RedirectMatcher;
use Cms\Seo\Redirect\RedirectTarget;
use Cms\Session\Session;
use Cms\Settings\SettingsService;
use Cms\Theme\ContentPresenter;
use Cms\Theme\PublicContent;
use Cms\Theme\RenderContext;
use Cms\Theme\TemplateResolver;
use Cms\Theme\ThemeRenderer;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Every public page (ADR-027): content items, the front page, archives,
 * term pages and search. Items a visitor may not see answer 404, so their
 * existence is not revealed; password-protected items show a form whose
 * POST unlocks them for the session.
 */
final readonly class FrontendController
{
    public const string UNLOCKED = 'frontend.unlocked';
    public const int PASSWORD_ATTEMPTS = 10;
    public const int PASSWORD_WINDOW = 900;
    public const int MAX_QUERY = 100;
    private const int MAX_UNLOCKED = 50;

    public function __construct(
        private RouteResolver $resolver,
        private ThemeRenderer $renderer,
        private ContentPresenter $presenter,
        private PublicContent $content,
        private ContentReader $reader,
        private UrlGenerator $urls,
        private LanguageUrls $languages,
        private TaxonomyRepository $taxonomies,
        private SettingsService $settings,
        private RateLimiter $limiter,
        private RequestContext $requestContext,
        private Responses $responses,
        private ClockInterface $clock,
        private RedirectMatcher $redirects,
        private PageSeo $seo,
        private SiteContext $site,
        private ContentTypeRepository $types,
        private SearchService $searcher,
        private FilterRegistry $filters,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        if (ErrorResponder::wantsJson($request)) {
            // The public site is HTML; API clients get the standard problem response.
            throw new NotFoundHttpException();
        }
        $path = rawurldecode(BasePath::routePath($request));
        $resolution = $this->resolver->resolve($path);
        // Managed redirects win over content (ADR-028).
        $managed = $this->redirects->match($path);
        if ($managed !== null) {
            $location = RedirectTarget::location($managed, BasePath::fromRequest($request), $request->getUri()->getQuery());
            if ($location !== null) {
                return $this->responses->redirect($location, $managed->status);
            }
            $this->begin($request, $resolution->language);

            return $this->notFound(410);
        }
        if ($resolution->kind === Resolution::REDIRECT && $resolution->location !== null) {
            $query = $request->getUri()->getQuery();

            return $this->responses->redirect(BasePath::fromRequest($request) . $resolution->location . ($query === '' ? '' : '?' . $query), 301);
        }
        $context = $this->begin($request, $resolution->language);

        if ($request->getMethod() === 'POST') {
            return $this->unlock($request, $resolution, $context);
        }

        return match ($resolution->kind) {
            Resolution::ITEM => $resolution->item !== null ? $this->item($request, $resolution->item, false) : $this->notFound(),
            Resolution::HOME => $this->home($request, $resolution),
            Resolution::ARCHIVE => $resolution->type !== null ? $this->archive($request, $resolution->type, $context) : $this->notFound(),
            Resolution::TERM => $this->term($request, $resolution, $context),
            Resolution::SEARCH => $this->search($request, $context),
            default => $this->notFound(),
        };
    }

    private function home(ServerRequestInterface $request, Resolution $resolution): ResponseInterface
    {
        if ($resolution->item !== null && $this->shown($resolution->item)) {
            return $this->item($request, $resolution->item, true);
        }
        $context = $this->renderer->context();
        $code = $context->languageCode();
        $context->canonical = $this->urls->home($code);
        $context->canonicalUrl = null;
        foreach (array_keys($this->languages->languages()) as $language) {
            $context->alternates[$language] = $this->urls->home($language);
        }
        $page = $this->pageNumber($request);
        $list = $this->listing($request, $code, [], null, '', $page);
        if ($list === null) {
            return $this->notFound();
        }
        $this->structuredData($context, [], true);

        return $this->renderer->render(TemplateResolver::home(), $list, 200, $this->cacheable($context));
    }

    private function item(ServerRequestInterface $request, ContentItem $item, bool $frontPage, int $status = 200, ?string $error = null): ResponseInterface
    {
        if (!$this->shown($item)) {
            return $this->notFound();
        }
        $context = $this->renderer->context();
        $context->item = $item;
        $userId = $context->user?->id;
        if (!$this->reader->isVisible($item, $userId, $context->staff, $this->isUnlocked($request, $item))) {
            if ($item->visibility !== 'password') {
                return $this->notFound();
            }
            $context->title = $item->title;
            $context->noindex = true;

            return $this->renderer->render(TemplateResolver::password(), [
                'item' => ['title' => $item->title, 'uuid' => $item->uuid],
                'password_form' => ['action' => $context->basePath . $context->path, 'csrf_token' => $this->session($request)?->csrfToken() ?? '', 'error' => $error],
            ], $status);
        }

        $view = $this->presenter->present($item, $item->language);
        $context->itemBlocks = is_array($view['blocks'] ?? null) ? $view['blocks'] : null;
        $context->title = $frontPage ? '' : (is_string($view['title']) ? $view['title'] : $item->title);
        $context->description = is_string($view['excerpt']) ? $view['excerpt'] : '';
        $context->canonical = $this->urls->item($item);
        $context->canonicalUrl = null;
        $context->noindex = $item->visibility !== 'public';
        if ($item->visibility === 'public' && is_array($view['translations'])) {
            foreach ($view['translations'] as $translation) {
                if (is_array($translation) && is_string($translation['language'] ?? null) && is_string($translation['url'] ?? null)) {
                    $context->alternates[$translation['language']] = $translation['url'];
                }
            }
        }
        $this->itemSeo($context, $item, $view, $frontPage);

        return $this->renderer->render(
            TemplateResolver::item($item->typeKey, $item->slug, $item->template, $frontPage),
            ['item' => $view],
            200,
            $item->visibility === 'public' && $this->cacheable($context),
        );
    }

    private function archive(ServerRequestInterface $request, ContentType $type, RenderContext $context): ResponseInterface
    {
        $code = $context->languageCode();
        $context->title = $type->plural($code);
        $context->canonical = $this->urls->archive($type, $code);
        $context->canonicalUrl = null;
        foreach (array_keys($this->languages->languages()) as $language) {
            $url = $this->urls->archive($type, $language);
            if ($url !== null) {
                $context->alternates[$language] = $url;
            }
        }
        // Archive views (ADR-038): the type's first view is the default, the
        // others are chosen with ?view=; an unknown view is not a page.
        $views = $type->archiveViews();
        $chosen = $request->getQueryParams()['view'] ?? null;
        $view = $views[0] ?? null;
        if ($chosen !== null) {
            $view = null;
            foreach ($views as $candidate) {
                if ($candidate['key'] === $chosen && $candidate !== $views[0]) {
                    $view = $candidate;
                }
            }
            if ($view === null) {
                return $this->notFound();
            }
        }
        $filter = null;
        $sort = '-published';
        if ($view !== null) {
            try {
                $filter = $this->content->filter([$type->key], $view['where'], $view['sort']);
                $sort = $view['sort'];
            } catch (ValidationException $e) {
                $this->logger->warning('The archive view {view} of {type} was refused.', ['view' => $view['key'], 'type' => $type->key, 'errors' => $e->errors]);
            }
            if ($view !== $views[0] && $context->canonical !== null) {
                $context->canonical .= '?view=' . rawurlencode($view['key']);
            }
        }
        $list = $this->listing($request, $code, [$type->key], null, '', $this->pageNumber($request), $filter, $sort, $view === null || $view === $views[0] ? null : $view['key']);
        if ($list === null) {
            return $this->notFound();
        }
        $this->structuredData($context, [$this->seo->breadcrumbs([$this->homeCrumb($code), ['name' => $context->title, 'url' => $this->absolute($context->canonical)]])]);
        $archiveUrl = $context->basePath . $context->path;
        $links = [];
        foreach ($views as $i => $candidate) {
            $links[] = [
                'key' => $candidate['key'],
                'label' => $candidate['label'][$code] ?? $candidate['label'][$this->languages->defaultLanguage()] ?? $candidate['key'],
                'url' => $i === 0 ? $archiveUrl : $archiveUrl . '?view=' . rawurlencode($candidate['key']),
                'current' => $candidate === $view,
            ];
        }

        return $this->renderer->render(
            TemplateResolver::archive($type->key),
            $list + ['archive' => ['title' => $type->plural($code), 'type' => $type->key, 'views' => $links, 'view' => $view['key'] ?? null]],
            200,
            $this->cacheable($context),
        );
    }

    private function term(ServerRequestInterface $request, Resolution $resolution, RenderContext $context): ResponseInterface
    {
        $term = $resolution->term;
        $taxonomy = $resolution->taxonomy;
        if ($term === null || $taxonomy === null) {
            return $this->notFound();
        }
        $code = $context->languageCode();
        $context->title = $term->name;
        $context->description = $term->description;
        $context->canonical = $this->urls->term($term);
        $context->canonicalUrl = null;
        foreach ($this->taxonomies->termTranslations($term->translationGroup) as $language => $translation) {
            $url = $this->urls->term($translation);
            if ($url !== null && $this->languages->language($language) !== null) {
                $context->alternates[$language] = $url;
            }
        }
        $list = $this->listing($request, $code, $taxonomy->contentTypes, $term->id, '', $this->pageNumber($request));
        if ($list === null) {
            return $this->notFound();
        }
        $this->structuredData($context, [$this->seo->breadcrumbs([$this->homeCrumb($code), ['name' => $term->name, 'url' => $this->absolute($context->canonical)]])]);

        return $this->renderer->render(
            TemplateResolver::taxonomy($taxonomy->key, $term->slug),
            $list + [
                'archive' => ['title' => $term->name, 'type' => null],
                'term' => ['name' => $term->name, 'slug' => $term->slug, 'description' => $term->description, 'taxonomy' => $taxonomy->key, 'taxonomy_name' => $taxonomy->name($code)],
            ],
            200,
            $this->cacheable($context),
        );
    }

    private function search(ServerRequestInterface $request, RenderContext $context): ResponseInterface
    {
        $parameters = $request->getQueryParams();
        $query = $parameters['q'] ?? '';
        $query = is_string($query) ? mb_substr(trim(preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $query) ?? ''), 0, self::MAX_QUERY) : '';
        $code = $context->languageCode();
        $context->title = $query;
        $context->noindex = true;
        $context->canonical = $this->urls->search($code);
        $context->canonicalUrl = null;
        $types = [];
        foreach ($this->types->all() as $type) {
            if ($type->isRoutable) {
                $types[] = ['key' => $type->key, 'label' => $type->plural($code)];
            }
        }
        $type = $parameters['type'] ?? '';
        $type = is_string($type) && in_array($type, array_column($types, 'key'), true) ? $type : '';
        $page = $this->pageNumber($request);
        $perPage = $this->settings->get(RoutingSettings::READING, 'per_page');
        $perPage = is_int($perPage) ? max(1, min(RoutingSettings::MAX_PER_PAGE, $perPage)) : 10;
        $results = $query === ''
            ? SearchResults::none()
            : $this->searcher->search($query, $code, $type === '' ? [] : [$type], $perPage, ($page - 1) * $perPage);
        $pages = (int) ceil($results->total / $perPage);
        if ($page > 1 && $page > $pages) {
            return $this->notFound();
        }
        $action = $context->basePath . $this->urls->search($code);
        $link = static function (int $number) use ($action, $query, $type): string {
            $values = array_filter(['q' => $query, 'type' => $type, 'page' => $number > 1 ? $number : null], static fn(mixed $v): bool => $v !== null && $v !== '');

            return $action . ($values === [] ? '' : '?' . http_build_query($values, '', '&', PHP_QUERY_RFC3986));
        };
        $entries = $this->presenter->list($results->items(), $code);
        $hits = [];
        foreach ($results->hits as $index => $hit) {
            $hits[] = ['entry' => $entries[$index], 'title' => $hit['title'], 'snippet' => $hit['snippet']];
        }

        return $this->renderer->render(TemplateResolver::search(), [
            'items' => $entries,
            'pagination' => [
                'page' => $page,
                'pages' => $pages,
                'total' => $results->total,
                'prev_url' => $page > 1 ? $link($page - 1) : null,
                'next_url' => $page < $pages ? $link($page + 1) : null,
            ],
            'search' => [
                'query' => $query,
                'total' => $results->total,
                'action' => $action,
                'type' => $type,
                'types' => $types,
                'results' => $hits,
                'indexed' => $results->indexed,
            ],
        ]);
    }

    private function unlock(ServerRequestInterface $request, Resolution $resolution, RenderContext $context): ResponseInterface
    {
        $item = $resolution->kind === Resolution::ITEM || $resolution->kind === Resolution::HOME ? $resolution->item : null;
        $session = $this->session($request);
        if ($item === null || $session === null || !$this->shown($item) || $item->visibility !== 'password') {
            return $this->notFound();
        }
        $key = 'content-password:' . ($this->requestContext->clientIp() ?? 'unknown');
        if ($this->limiter->tooManyAttempts($key, self::PASSWORD_ATTEMPTS)) {
            return $this->item($request, $item, false, 429, 'frontend.password.throttled')->withHeader('Retry-After', (string) self::PASSWORD_WINDOW);
        }
        $body = $request->getParsedBody();
        $password = is_array($body) && is_string($body['password'] ?? null) ? $body['password'] : '';
        if ($password === '' || strlen($password) > 1024 || !$this->reader->checkPassword($item, $password)) {
            $this->limiter->hit($key, self::PASSWORD_WINDOW);

            return $this->item($request, $item, false, 403, 'frontend.password.wrong');
        }
        $unlocked = $session->get(self::UNLOCKED, []);
        $unlocked = is_array($unlocked) ? array_values(array_filter($unlocked, 'is_string')) : [];
        $unlocked = array_slice(array_values(array_unique([...$unlocked, $item->uuid])), -self::MAX_UNLOCKED);
        $session->set(self::UNLOCKED, $unlocked);

        return $this->responses->redirect($context->basePath . $context->path, 303);
    }

    /**
     * @param list<string> $types
     *
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, pages: int, total: int, prev_url: ?string, next_url: ?string}}|null null when the page number is past the end
     */
    private function listing(ServerRequestInterface $request, string $language, array $types, ?int $termId, string $search, int $page, ?FieldFilter $filter = null, string $sort = '-published', ?string $view = null): ?array
    {
        $perPage = $this->settings->get(RoutingSettings::READING, 'per_page');
        $perPage = is_int($perPage) ? max(1, min(RoutingSettings::MAX_PER_PAGE, $perPage)) : 10;
        $result = $this->content->list($language, $types, $termId, $search, $perPage, ($page - 1) * $perPage, $filter, $sort);
        $pages = (int) ceil($result['total'] / $perPage);
        if ($page > 1 && $page > $pages) {
            return null;
        }
        $context = $this->renderer->context();
        $base = $context->basePath . $context->path;
        $query = $request->getQueryParams();
        $link = static function (int $number) use ($base, $query, $view): string {
            $parameters = array_filter(['q' => is_string($query['q'] ?? null) ? $query['q'] : null, 'view' => $view, 'page' => $number > 1 ? $number : null], static fn(mixed $v): bool => $v !== null && $v !== '');

            return $base . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        };
        if ($page > 1) {
            $context->noindex = $context->noindex || $search !== '';
            if ($context->canonical !== null) {
                $context->canonical .= (str_contains($context->canonical, '?') ? '&' : '?') . 'page=' . $page;
            }
        }

        return [
            'items' => $this->presenter->list($result['items'], $language),
            'pagination' => [
                'page' => $page,
                'pages' => $pages,
                'total' => $result['total'],
                'prev_url' => $page > 1 ? $link($page - 1) : null,
                'next_url' => $page < $pages ? $link($page + 1) : null,
            ],
        ];
    }

    private function pageNumber(ServerRequestInterface $request): int
    {
        $page = $request->getQueryParams()['page'] ?? '1';

        return is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/D', $page) === 1 ? (int) $page : 1;
    }

    /** Live and not trashed. */
    private function shown(ContentItem $item): bool
    {
        return !$item->isTrashed() && $item->isLive($this->clock->now());
    }

    private function isUnlocked(ServerRequestInterface $request, ContentItem $item): bool
    {
        $unlocked = $this->session($request)?->get(self::UNLOCKED, []);

        return is_array($unlocked) && in_array($item->uuid, $unlocked, true);
    }

    private function cacheable(RenderContext $context): bool
    {
        return $context->user === null;
    }

    private function session(ServerRequestInterface $request): ?Session
    {
        $session = $request->getAttribute(RequestAttribute::SESSION);

        return $session instanceof Session ? $session : null;
    }

    /**
     * The not-found page; 410 (a managed "gone" redirect) uses the same
     * page with its own status.
     */
    private function notFound(int $status = 404): ResponseInterface
    {
        $context = $this->renderer->context();
        $context->title = '';
        $context->item = null;
        $context->noindex = true;
        $context->canonical = null;
        $context->canonicalUrl = null;
        $context->alternates = [];
        $context->image = null;
        $context->structuredData = [];

        return $this->renderer->render(TemplateResolver::error(404), ['error' => ['status' => 404]], $status);
    }

    private function begin(ServerRequestInterface $request, string $language): RenderContext
    {
        $context = $this->renderer->begin($request, $language);
        $context->discourage = $this->seo->site()->discourageIndexing;

        return $context;
    }

    /**
     * The item's SEO meta, social image and structured data (ADR-028).
     *
     * @param array<string, mixed> $view
     */
    private function itemSeo(RenderContext $context, ContentItem $item, array $view, bool $frontPage): void
    {
        $meta = $this->seo->itemMeta($item->id);
        if ($meta->title !== '') {
            $context->title = $meta->title;
        }
        if ($meta->description !== '') {
            $context->description = $meta->description;
        }
        $context->noindex = $context->noindex || $meta->noindex;
        $context->nofollow = $meta->nofollow;
        $context->image = $this->seo->socialImage($meta->image, $item->language);
        $type = $this->types->findById($item->typeId);
        $url = $this->absolute($context->canonical);
        $nodes = [];
        if (!$frontPage && $url !== null) {
            $trail = [$this->homeCrumb($item->language)];
            foreach (is_array($view['parents'] ?? null) ? $view['parents'] : [] as $parent) {
                if (is_array($parent) && is_string($parent['title'] ?? null)) {
                    $trail[] = ['name' => $parent['title'], 'url' => $this->absolute(is_string($parent['url'] ?? null) ? $parent['url'] : null)];
                }
            }
            $archive = $type === null ? null : $this->urls->archive($type, $item->language);
            if ($type !== null && $archive !== null && !$type->isHierarchical) {
                $trail[] = ['name' => $type->plural($item->language), 'url' => $this->absolute($archive)];
            }
            $title = is_string($view['title'] ?? null) ? $view['title'] : $item->title;
            $trail[] = ['name' => $title, 'url' => $url];
            $nodes[] = $this->seo->breadcrumbs($trail);
            if ($type !== null && !$type->isHierarchical) {
                $context->ogType = 'article';
                $published = $view['published_at'] ?? null;
                $nodes[] = $this->seo->article([
                    'headline' => $title,
                    'description' => $context->description,
                    'url' => $url,
                    'published' => $published instanceof \DateTimeInterface ? $published : $item->createdAt,
                    'modified' => $item->updatedAt,
                    'language' => $item->language,
                    'image' => $context->image['url'] ?? null,
                ]);
            }
        }
        if ($url !== null && $this->filters->has('seo.head')) {
            $this->headFilter($context, $item, $url);
        }
        if ($url !== null && $this->filters->has('seo.structured_data')) {
            $added = $this->filters->apply('seo.structured_data', $nodes, ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language, 'url' => $url]);
            if (is_array($added)) {
                $nodes = [];
                foreach ($added as $node) {
                    if (is_array($node) && $node !== [] && !array_is_list($node)) {
                        $nodes[] = array_filter($node, static fn(mixed $value, int|string $key): bool => is_string($key), ARRAY_FILTER_USE_BOTH);
                    }
                }
            }
        }
        $this->structuredData($context, $nodes, $frontPage);
    }

    /**
     * Plugins may point the canonical address elsewhere and add robots
     * restrictions, never lift them (ADR-041).
     */
    private function headFilter(RenderContext $context, ContentItem $item, string $url): void
    {
        $head = $this->filters->apply('seo.head', ['canonical' => $url, 'robots' => ['noindex' => $context->noindex, 'nofollow' => $context->nofollow]], ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language, 'url' => $url]);
        if (!is_array($head)) {
            return;
        }
        $canonical = $head['canonical'] ?? $url;
        if ($canonical !== $url) {
            if (is_string($canonical) && self::isAbsoluteUrl($canonical)) {
                $context->canonicalUrl = $canonical;
            } else {
                $this->logger->warning('A plugin set an invalid canonical address; it was ignored.', ['item' => $item->uuid]);
            }
        }
        $robots = is_array($head['robots'] ?? null) ? $head['robots'] : [];
        $context->noindex = $context->noindex || ($robots['noindex'] ?? false) === true;
        $context->nofollow = $context->nofollow || ($robots['nofollow'] ?? false) === true;
    }

    /** An absolute http(s) URL with a host, without spaces or control characters, at most 2,000 characters. */
    private static function isAbsoluteUrl(string $url): bool
    {
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== '';
    }

    /**
     * The page's JSON-LD graph: the Organization always, the WebSite on
     * home pages, then the page's own nodes.
     *
     * @param list<array<string, mixed>|null> $nodes
     */
    private function structuredData(RenderContext $context, array $nodes, bool $home = false): void
    {
        $code = $context->languageCode();
        $homeUrl = $this->site->url($this->urls->home($code));
        $graph = [$this->seo->organization($this->site->url($this->urls->home($this->languages->defaultLanguage())), $code)];
        if ($home) {
            $graph[] = $this->seo->website($homeUrl, $this->site->url($this->urls->search($code)), $code);
        }
        foreach ($nodes as $node) {
            if ($node !== null) {
                $graph[] = $node;
            }
        }
        $context->structuredData = $graph;
        $context->image ??= $this->seo->socialImage(null, $code);
    }

    /**
     * @return array{name: string, url: string}
     */
    private function homeCrumb(string $language): array
    {
        return ['name' => $this->site->name, 'url' => $this->site->url($this->urls->home($language))];
    }

    private function absolute(?string $path): ?string
    {
        return $path === null ? null : $this->site->url($path);
    }

}
