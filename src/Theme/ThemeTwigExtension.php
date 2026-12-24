<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Block\BlockRenderer;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Block\ReusableBlockSource;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Events\FilterRegistry;
use Cms\Foundation\Application;
use Cms\I18n\LocaleFormatter;
use Cms\I18n\LocaleFormatterFactory;
use Cms\Routing\LanguageUrls;
use Cms\Routing\UrlGenerator;
use Psr\Log\LoggerInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/**
 * The functions themes use (THEME_DEVELOPMENT.md §5). They read the page
 * being rendered from RenderContext. URLs include the installation's base
 * path; seo_head() gives absolute ones.
 *
 * @internal
 */
final class ThemeTwigExtension extends AbstractExtension
{
    private ?LocaleFormatter $formatter = null;
    private string $formatterFor = '';

    public function __construct(
        private readonly RenderContext $context,
        private readonly UrlGenerator $urls,
        private readonly LanguageUrls $languages,
        private readonly ThemeTranslator $translator,
        private readonly BlockTypeRegistry $blockTypes,
        private readonly ReusableBlockSource $reusable,
        private readonly LoggerInterface $logger,
        private readonly PublicContent $content,
        private readonly ContentPresenter $presenter,
        private readonly ContentItemRepository $items,
        private readonly LocaleFormatterFactory $formatters,
        private readonly SiteContext $site,
        private readonly FilterRegistry $filters,
        private readonly Application $app,
    ) {}

    public function getFunctions(): array
    {
        $safe = ['is_safe' => ['html']];

        return [
            new TwigFunction('t', $this->translate(...)),
            new TwigFunction('url', $this->url(...)),
            new TwigFunction('url_path', fn(string $path): string => $this->context->basePath . $this->urls->path($this->context->languageCode(), $path)),
            new TwigFunction('home_url', fn(?string $language = null): string => $this->context->basePath . $this->urls->home($language ?? $this->context->languageCode())),
            new TwigFunction('search_url', fn(): string => $this->context->basePath . $this->urls->search($this->context->languageCode())),
            new TwigFunction('asset', $this->asset(...)),
            new TwigFunction('core_asset', fn(string $path): string => $this->context->basePath . '/assets/core/' . LanguageUrls::encode(ltrim(str_replace('..', '', $path), '/'))),
            new TwigFunction('render_blocks', $this->renderBlocks(...), ['needs_environment' => true] + $safe),
            new TwigFunction('field', static fn(mixed $item, string $key): mixed => is_array($item) && is_array($item['fields'] ?? null) ? ($item['fields'][$key] ?? null) : null),
            new TwigFunction('query', $this->query(...)),
            new TwigFunction('language_switcher', $this->languageSwitcher(...)),
            new TwigFunction('seo_head', $this->seoHead(...), $safe),
            new TwigFunction('format_date', fn(mixed $value, string $style = 'medium'): string => $value instanceof \DateTimeInterface ? $this->formatter()->date($value, $style) : ''),
            new TwigFunction('format_datetime', fn(mixed $value): string => $value instanceof \DateTimeInterface ? $this->formatter()->dateTime($value) : ''),
            new TwigFunction('iso_date', fn(mixed $value): string => $value instanceof \DateTimeInterface ? $this->formatter()->iso($value) : ''),
            new TwigFunction('format_number', fn(mixed $value): string => is_int($value) || is_float($value) ? $this->formatter()->number($value) : ''),
            new TwigFunction('csp_nonce', fn(): string => $this->context->nonce),
            new TwigFunction('hook', $this->hook(...), $safe),
        ];
    }

    /**
     * Output of a theme hook from installed extensions (trusted HTML).
     *
     * @param array<string, mixed> $vars
     */
    private function hook(string $name, array $vars = []): Markup
    {
        $html = '';
        foreach ($this->app->providersImplementing(ThemeHookProviderInterface::class) as $provider) {
            $html .= $provider->renderHook('theme.' . $name, $vars + ['language' => $this->context->languageCode()]);
        }

        return new Markup($html, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function translate(string $key, array $parameters = []): string
    {
        return $this->translator->translate($this->context->theme, $key, $parameters, $this->context->languageCode(), $this->formatter()->icuLocale);
    }

    private function url(mixed $target): ?string
    {
        $path = match (true) {
            is_array($target) && is_string($target['url'] ?? null) => $target['url'],
            $target instanceof ContentItem => $this->urls->item($target),
            is_string($target) => ($item = $this->items->findByUuid($target)) === null ? null : $this->urls->item($item),
            default => null,
        };

        return $path === null ? null : $this->context->basePath . $path;
    }

    private function asset(string $path): string
    {
        $path = ltrim($path, '/');
        if (!str_contains($path, '..')) {
            foreach ($this->context->theme->themes ?? [] as $theme) {
                if (is_file($theme->path . '/assets/' . $path)) {
                    return $this->context->basePath . AssetPublisher::baseUrl($theme) . '/' . LanguageUrls::encode($path);
                }
            }
        }

        return $this->context->basePath . '/assets/missing/' . LanguageUrls::encode(str_replace('..', '', $path));
    }

    /**
     * @param array<mixed>|null $blocks
     */
    private function renderBlocks(Environment $twig, mixed $blocks): string
    {
        if (!is_array($blocks)) {
            return '';
        }
        // Plugins may adjust the blocks before rendering (filter "content.render.blocks", ADR-029),
        // told which item they belong to when they are its body (ADR-038).
        if ($this->filters->has('content.render.blocks')) {
            $item = $this->context->item;
            $owner = $item !== null && $this->context->itemBlocks === $blocks ? ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language] : null;
            $filtered = $this->filters->apply('content.render.blocks', $blocks, $this->context->languageCode(), $owner);
            $blocks = is_array($filtered) ? $filtered : $blocks;
        }

        return (new BlockRenderer($this->blockTypes, $twig, $this->reusable, $this->logger))->render($blocks, $this->context->languageCode());
    }

    /**
     * Live, public items for a theme (ADR-027, ADR-038). Parameters: type (a
     * key or a list), limit, offset, where (conditions on indexed fields,
     * see FieldFilter) and sort ("published", "title" or an indexed field
     * key, "-" in front for descending). A query the types' fields cannot
     * answer is logged and returns nothing.
     *
     * @param array<string, mixed> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function query(array $parameters = []): array
    {
        $types = $parameters['type'] ?? [];
        $types = is_string($types) ? [$types] : (is_array($types) ? array_values(array_filter($types, 'is_string')) : []);
        $limit = is_int($parameters['limit'] ?? null) ? $parameters['limit'] : 10;
        $offset = is_int($parameters['offset'] ?? null) ? $parameters['offset'] : 0;
        $where = is_array($parameters['where'] ?? null) ? $parameters['where'] : [];
        $sort = is_string($parameters['sort'] ?? null) ? $parameters['sort'] : '-published';
        try {
            $filter = $this->content->filter($types, $where, $sort);
        } catch (ValidationException $e) {
            $this->logger->warning('A theme query was refused.', ['errors' => $e->errors]);

            return [];
        }
        $result = $this->content->list($this->context->languageCode(), $types, null, '', $limit, $offset, $filter, $sort);

        return $this->presenter->list($result['items'], $this->context->languageCode());
    }

    /**
     * Every enabled language, linked to this page's translation when there
     * is one and to that language's home page otherwise.
     *
     * @return list<array{code: string, name: string, url: string, current: bool, dir: string, translated: bool}>
     */
    private function languageSwitcher(): array
    {
        $links = [];
        foreach ($this->languages->languages() as $code => $language) {
            $translated = isset($this->context->alternates[$code]);
            $links[] = [
                'code' => $code,
                'name' => $language->nativeName,
                'url' => $this->context->basePath . ($this->context->alternates[$code] ?? $this->urls->home($code)),
                'current' => $code === $this->context->languageCode(),
                'dir' => $language->direction,
                'translated' => $translated,
            ];
        }

        return $links;
    }

    /**
     * The page's head meta (ADR-027, ADR-028): title, description, robots,
     * canonical URL, hreflang alternates, Open Graph, Twitter card and the
     * JSON-LD graph. Every URL is absolute.
     */
    private function seoHead(): string
    {
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $c = $this->context;
        $title = $c->title === '' ? $this->site->name : $c->title . ' – ' . $this->site->name;
        $description = mb_substr($c->description, 0, 300);
        $noindex = $c->noindex || $c->discourage;
        $html = '<title>' . $e($title) . "</title>\n";
        if ($description !== '') {
            $html .= '<meta name="description" content="' . $e($description) . "\">\n";
        }
        $robots = array_keys(array_filter(['noindex' => $noindex, 'nofollow' => $c->nofollow || $c->discourage]));
        if ($robots !== []) {
            $html .= '<meta name="robots" content="' . implode(', ', $robots) . "\">\n";
        }
        if ($c->canonical !== null) {
            $html .= '<link rel="canonical" href="' . $e($c->canonicalUrl ?? $this->site->url($c->canonical)) . "\">\n";
        }
        // A page whose canonical address is elsewhere (ADR-041) names no alternates of its own.
        if (!$noindex && $c->canonicalUrl === null && count($c->alternates) > 1) {
            foreach ($c->alternates as $code => $path) {
                $html .= '<link rel="alternate" hreflang="' . $e($code) . '" href="' . $e($this->site->url($path)) . "\">\n";
            }
            $default = $c->alternates[$this->languages->defaultLanguage()] ?? null;
            if ($default !== null) {
                $html .= '<link rel="alternate" hreflang="x-default" href="' . $e($this->site->url($default)) . "\">\n";
            }
        }
        if ($c->canonical !== null) {
            $html .= $this->openGraph($c->title === '' ? $this->site->name : $c->title, $description, $e);
        }
        if ($c->structuredData !== []) {
            $json = self::jsonLd($c->structuredData);
            $html .= '<script type="application/ld+json" nonce="' . $e($c->nonce) . '">' . $json . "</script>\n";
        }

        return $html;
    }

    /**
     * @param \Closure(string): string $e
     */
    private function openGraph(string $title, string $description, \Closure $e): string
    {
        $c = $this->context;
        $meta = static fn(string $attribute, string $name, string $value): string => '<meta ' . $attribute . '="' . $name . '" content="' . $e($value) . "\">\n";
        $locale = static fn(?string $value): string => str_replace('-', '_', $value ?? '');
        $html = $meta('property', 'og:type', $c->ogType);
        $html .= $meta('property', 'og:site_name', $this->site->name);
        $html .= $meta('property', 'og:title', $title);
        if ($description !== '') {
            $html .= $meta('property', 'og:description', $description);
        }
        $html .= $meta('property', 'og:url', $c->canonicalUrl ?? $this->site->url($c->canonical ?? '/'));
        $html .= $meta('property', 'og:locale', $locale($c->language->locale ?? $c->languageCode()));
        foreach (array_keys($c->alternates) as $code) {
            if ($code !== $c->languageCode()) {
                $html .= $meta('property', 'og:locale:alternate', $locale($this->languages->language($code)->locale ?? $code));
            }
        }
        $image = $c->image;
        if ($image !== null) {
            $html .= $meta('property', 'og:image', $image['url']);
            if ($image['width'] !== null && $image['height'] !== null) {
                $html .= $meta('property', 'og:image:width', (string) $image['width']);
                $html .= $meta('property', 'og:image:height', (string) $image['height']);
            }
            if ($image['alt'] !== '') {
                $html .= $meta('property', 'og:image:alt', $image['alt']);
            }
        }
        $html .= $meta('name', 'twitter:card', $image === null ? 'summary' : 'summary_large_image');

        return $html;
    }

    /**
     * JSON for a `<script type="application/ld+json">` element: `<`, `>`, `&`
     * and quotes are escaped, so no value can end the element.
     *
     * @param list<array<string, mixed>> $nodes
     */
    public static function jsonLd(array $nodes): string
    {
        return json_encode(
            ['@context' => 'https://schema.org', '@graph' => $nodes],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    private function formatter(): LocaleFormatter
    {
        $code = $this->context->languageCode();
        if ($this->formatter === null || $this->formatterFor !== $code) {
            $this->formatter = $this->formatters->for($code, $this->site->timezone);
            $this->formatterFor = $code;
        }

        return $this->formatter;
    }
}
