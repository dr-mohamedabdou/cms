<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;

/**
 * The government_finder() Twig function behind the government/service_finder
 * block (ADR-042): services by title, narrowed by the block's category and,
 * from the visitor's GET form, by text or service code, category (with its
 * subcategories), audience and channel, and paged. The form's values are
 * read with Visitor::query(), checked against the choices offered, and
 * printed back escaped by the template.
 */
final class Finder
{
    /** Query-string parameters of the form. */
    public const string TEXT = 'q';
    public const string CATEGORY = 'category';
    public const string AUDIENCE = 'audience';
    public const string CHANNEL = 'channel';
    public const string PAGE = 'services_page';

    public const int DEFAULT_COUNT = 20;
    public const int MAX_COUNT = 50;

    /** A list condition takes at most 50 values (ADR-038). */
    private const int MAX_TERMS = 50;

    /**
     * government_finder(attrs, language).
     *
     * @return array<string, mixed>
     */
    public function finder(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $visitor = $context->visitor();
        $content = $context->content();
        $count = self::count($attrs['count'] ?? null);
        $t = new Texts($context, $language);

        $categories = $content->terms(Schema::CATEGORY, $language);
        $slug = is_string($attrs['category'] ?? null) ? trim($attrs['category']) : '';
        $root = null;
        foreach ($categories as $term) {
            if ($slug !== '' && $term['slug'] === $slug) {
                $root = $term;
            }
        }
        $scope = $root === null ? null : self::subtree($categories, $root['uuid']);
        $offered = $scope === null ? $categories : array_values(array_filter($categories, static fn(array $term): bool => in_array($term['uuid'], $scope, true)));
        $category = strtolower($visitor->query(self::CATEGORY));
        $category = in_array($category, array_column($offered, 'uuid'), true) ? $category : '';
        $audiences = $content->terms(Schema::AUDIENCE, $language);
        $audience = strtolower($visitor->query(self::AUDIENCE));
        $audience = in_array($audience, array_column($audiences, 'uuid'), true) ? $audience : '';
        $channel = $visitor->query(self::CHANNEL);
        $channel = isset(Schema::CHANNELS[$channel]) ? $channel : '';
        $text = mb_substr(trim($visitor->query(self::TEXT)), 0, 100);

        $where = [];
        $filter = $category !== '' ? self::subtree($categories, $category) : $scope;
        if ($filter !== null) {
            $where['taxonomy:' . Schema::CATEGORY] = array_slice($filter, 0, self::MAX_TERMS);
        }
        if ($audience !== '') {
            $where['taxonomy:' . Schema::AUDIENCE] = $audience;
        }
        if ($channel !== '') {
            $where['channels'] = $channel;
        }
        $page = ctype_digit($visitor->query(self::PAGE)) ? max(1, (int) $visitor->query(self::PAGE)) : 1;
        $result = ['items' => [], 'total' => 0];
        // A service code finds its service; otherwise the text is searched in titles and summaries.
        if ($text !== '' && preg_match('/^[\p{L}\p{N}._\/-]{1,32}$/uD', $text) === 1) {
            $result = $content->query(Schema::SERVICE, $language, $where + ['code' => $text], 'title', $count, ($page - 1) * $count);
        }
        if ($result['total'] === 0) {
            $result = $content->query(Schema::SERVICE, $language, $where, 'title', $count, ($page - 1) * $count, $text);
        }

        $services = [];
        foreach ($result['items'] as $item) {
            $service = ServiceView::from($item);
            $services[] = [
                'title' => $service->title,
                'url' => Display::url($context, $service->url),
                'excerpt' => $service->excerpt,
                'code' => $service->code,
                'online' => $service->online(),
                'free' => $service->free(),
                'duration' => Display::duration($context, $language, $service),
            ];
        }
        $state = array_filter([self::TEXT => $text, self::CATEGORY => $category, self::AUDIENCE => $audience, self::CHANNEL => $channel], static fn(string $v): bool => $v !== '');
        $path = $visitor->path();
        $action = $visitor->url($path === '' ? '/' : $path);
        $link = static fn(array $parameters): string => $action . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $pages = max(1, (int) ceil($result['total'] / $count));
        $depth = $root === null ? 0 : $root['depth'];
        $channels = [];
        foreach (array_keys(Schema::CHANNELS) as $value) {
            $channels[] = ['value' => $value, 'label' => $t('government.channel.' . $value)];
        }

        return [
            'id' => 'government-finder',
            'services' => $services,
            'total' => $result['total'],
            'form' => [
                'action' => $action,
                'text' => $text,
                'category' => $category,
                'categories' => array_map(static fn(array $term): array => ['uuid' => $term['uuid'], 'label' => str_repeat('— ', max(0, $term['depth'] - $depth)) . $term['name']], $offered),
                'audience' => $audience,
                'audiences' => array_map(static fn(array $term): array => ['uuid' => $term['uuid'], 'label' => $term['name']], $audiences),
                'channel' => $channel,
                'channels' => $channels,
                'filtered' => $state !== [],
            ],
            'pages' => $pages,
            'page' => min($page, $pages),
            'previous' => $page > 1 ? $link($state + ($page > 2 ? [self::PAGE => (string) ($page - 1)] : [])) : null,
            'next' => $page < $pages ? $link($state + [self::PAGE => (string) ($page + 1)]) : null,
            'text' => [
                'search' => $t('government.finder.label'),
                'text' => $t('government.finder.text'),
                'text_hint' => $t('government.finder.text_hint'),
                'category' => $t('government.finder.category'),
                'any_category' => $t('government.finder.any_category'),
                'audience' => $t('government.finder.audience'),
                'any_audience' => $t('government.finder.any_audience'),
                'channel' => $t('government.finder.channel'),
                'any_channel' => $t('government.finder.any_channel'),
                'submit' => $t('government.finder.submit'),
                'clear' => $t('government.finder.clear'),
                'results' => $t('government.finder.results', ['count' => $result['total']]),
                'empty' => $t('government.finder.empty'),
                'list' => $t('government.block.service_finder'),
                'code' => $t('government.service.code'),
                'online' => $t('government.card.online'),
                'free' => $t('government.service.free'),
                'duration' => $t('government.service.duration'),
                'pages' => $t('government.pages'),
                'previous' => $t('government.previous'),
                'next' => $t('government.next'),
                'page' => $t('government.page', ['page' => min($page, $pages), 'pages' => $pages]),
            ],
        ];
    }

    /**
     * A term and the terms under it, in tree order.
     *
     * @param list<array{uuid: string, name: string, slug: string, parent: ?string, depth: int}> $terms
     *
     * @return list<string>
     */
    public static function subtree(array $terms, string $root): array
    {
        $within = [$root => true];
        foreach ($terms as $term) {
            if ($term['parent'] !== null && isset($within[$term['parent']])) {
                $within[$term['uuid']] = true;
            }
        }

        return array_keys($within);
    }

    public static function count(mixed $value): int
    {
        return is_int($value) || is_float($value) ? max(5, min(self::MAX_COUNT, (int) $value)) : self::DEFAULT_COUNT;
    }
}
