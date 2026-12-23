<?php

declare(strict_types=1);

namespace CmsDocuments;

use Cms\Extension\Api\PluginContext;

/**
 * The documents_library() Twig function behind the documents/library block
 * (ADR-040): documents newest issued first, narrowed by the block's
 * category and, from the visitor's GET form, by text or reference,
 * category, year and status, and paged. The form's values are read with
 * Visitor::query(), checked against the choices offered, and printed back
 * escaped by the template.
 */
final class Library
{
    /** Query-string parameters of the search form. */
    public const string TEXT = 'q';
    public const string CATEGORY = 'category';
    public const string YEAR = 'year';
    public const string STATUS = 'status';
    public const string PAGE = 'documents_page';

    /** Status choices of the form: in force (the default), superseded, withdrawn, any. */
    public const string CURRENT = 'current';
    public const string ANY = 'any';

    public const int DEFAULT_COUNT = 20;
    public const int MAX_COUNT = 50;

    /** Years offered in the form, counting back from the newest document. */
    public const int YEARS = 30;

    /** A list condition takes at most 50 values (ADR-038). */
    private const int MAX_TERMS = 50;

    /**
     * documents_library(attrs, language).
     *
     * @return array<string, mixed>
     */
    public function library(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $visitor = $context->visitor();
        $content = $context->content();
        $count = self::count($attrs['count'] ?? null);
        $withForm = ($attrs['hide_search'] ?? false) !== true;
        $old = ($attrs['include_old'] ?? false) === true;

        $terms = $content->terms(Schema::TAXONOMY, $language);
        $slug = is_string($attrs['category'] ?? null) ? trim($attrs['category']) : '';
        $root = null;
        foreach ($terms as $term) {
            if ($slug !== '' && $term['slug'] === $slug) {
                $root = $term['uuid'];
            }
        }
        $scope = $root === null ? null : self::subtree($terms, $root);
        $offered = $scope === null ? $terms : array_values(array_filter($terms, static fn(array $t): bool => in_array($t['uuid'], $scope, true)));
        $category = $withForm ? strtolower($visitor->query(self::CATEGORY)) : '';
        $category = in_array($category, array_column($offered, 'uuid'), true) ? $category : '';
        $text = $withForm ? trim($visitor->query(self::TEXT)) : '';
        $text = mb_substr($text, 0, 100);
        $status = $withForm && $old ? $visitor->query(self::STATUS) : '';
        $statuses = $old ? [self::CURRENT, Schema::SUPERSEDED, Schema::WITHDRAWN, self::ANY] : [self::CURRENT];
        $status = in_array($status, $statuses, true) ? $status : ($old ? self::ANY : self::CURRENT);
        $years = self::years($context, $language);
        $year = $withForm ? $visitor->query(self::YEAR) : '';
        $year = in_array($year, $years, true) ? $year : '';

        $where = [];
        $filter = $category !== '' ? self::subtree($terms, $category) : $scope;
        if ($filter !== null) {
            $where['taxonomy:' . Schema::TAXONOMY] = array_slice($filter, 0, self::MAX_TERMS);
        }
        $where += match ($status) {
            self::CURRENT => ['status' => null],
            Schema::SUPERSEDED, Schema::WITHDRAWN => ['status' => $status],
            default => [],
        };
        if ($year !== '') {
            $where['issued'] = ['gte' => $year . '-01-01', 'lt' => ((int) $year + 1) . '-01-01'];
        }
        $page = max(1, (int) (ctype_digit($visitor->query(self::PAGE)) ? $visitor->query(self::PAGE) : '1'));
        $result = ['items' => [], 'total' => 0];
        if ($filter !== []) {
            // A reference number finds its document; otherwise the text is searched in titles and summaries.
            if ($text !== '') {
                $result = $content->query(Schema::TYPE, $language, $where + ['reference' => $text], '-issued', $count, ($page - 1) * $count);
            }
            if ($result['total'] === 0) {
                $result = $content->query(Schema::TYPE, $language, $where, '-issued', $count, ($page - 1) * $count, $text);
            }
        }

        $documents = [];
        foreach ($result['items'] as $item) {
            $documents[] = Display::entry($context, DocumentView::from($item), $language);
        }
        $state = array_filter([self::TEXT => $text, self::CATEGORY => $category, self::YEAR => $year, self::STATUS => $old && $status !== self::ANY ? $status : ''], static fn(string $v): bool => $v !== '');
        $path = $visitor->path();
        $action = $visitor->url($path === '' ? '/' : $path);
        $link = static fn(array $parameters): string => $action . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $pages = max(1, (int) ceil($result['total'] / $count));

        return [
            'id' => 'documents-library',
            'documents' => $documents,
            'total' => $result['total'],
            'form' => $withForm ? [
                'action' => $action,
                'text' => $text,
                'category' => $category,
                'categories' => array_map(static fn(array $term): array => ['uuid' => $term['uuid'], 'label' => str_repeat('— ', max(0, $term['depth'] - ($scope === null ? 0 : self::depthOf($terms, $root)))) . $term['name']], $offered),
                'year' => $year,
                'years' => $years,
                'status' => $old ? $status : '',
                'statuses' => $old ? array_map(static fn(string $s): array => ['value' => $s, 'label' => Display::t($context, $language, 'documents.filter.' . $s)], $statuses) : [],
                'filtered' => $state !== [],
            ] : null,
            'pages' => $pages,
            'page' => min($page, $pages),
            'previous' => $page > 1 ? $link($state + ($page > 2 ? [self::PAGE => (string) ($page - 1)] : [])) : null,
            'next' => $page < $pages ? $link($state + [self::PAGE => (string) ($page + 1)]) : null,
            'text' => [
                'search' => Display::t($context, $language, 'documents.search.label'),
                'text' => Display::t($context, $language, 'documents.search.text'),
                'text_hint' => Display::t($context, $language, 'documents.search.text_hint'),
                'category' => Display::t($context, $language, 'documents.search.category'),
                'any_category' => Display::t($context, $language, 'documents.search.any_category'),
                'year' => Display::t($context, $language, 'documents.search.year'),
                'any_year' => Display::t($context, $language, 'documents.search.any_year'),
                'status' => Display::t($context, $language, 'documents.search.status'),
                'submit' => Display::t($context, $language, 'documents.search.submit'),
                'clear' => Display::t($context, $language, 'documents.search.clear'),
                'results' => Display::t($context, $language, 'documents.search.results', ['count' => $result['total']]),
                'empty' => Display::t($context, $language, 'documents.search.empty'),
                'list' => Display::t($context, $language, 'documents.block.library'),
                'reference' => Display::t($context, $language, 'documents.details.reference'),
                'issued' => Display::t($context, $language, 'documents.details.issued'),
                'download' => Display::t($context, $language, 'documents.details.download'),
                'pages' => Display::t($context, $language, 'documents.pages'),
                'previous' => Display::t($context, $language, 'documents.previous'),
                'next' => Display::t($context, $language, 'documents.next'),
                'page' => Display::t($context, $language, 'documents.page', ['page' => min($page, $pages), 'pages' => $pages]),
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

    /**
     * The years offered: from the newest issue date back to the oldest, at
     * most YEARS of them, newest first.
     *
     * @return list<string>
     */
    private static function years(PluginContext $context, string $language): array
    {
        $content = $context->content();
        $newest = $content->query(Schema::TYPE, $language, ['issued' => ['gte' => '0001-01-01']], '-issued', 1)['items'][0] ?? null;
        $oldest = $content->query(Schema::TYPE, $language, ['issued' => ['gte' => '0001-01-01']], 'issued', 1)['items'][0] ?? null;
        if ($newest === null || $oldest === null) {
            return [];
        }
        $last = (int) substr(DocumentView::from($newest)->issued, 0, 4);
        $first = max((int) substr(DocumentView::from($oldest)->issued, 0, 4), $last - self::YEARS + 1);
        $years = [];
        for ($year = $last; $year >= $first && $year > 0; --$year) {
            $years[] = (string) $year;
        }

        return $years;
    }

    /**
     * @param list<array{uuid: string, name: string, slug: string, parent: ?string, depth: int}> $terms
     */
    private static function depthOf(array $terms, ?string $uuid): int
    {
        foreach ($terms as $term) {
            if ($term['uuid'] === $uuid) {
                return $term['depth'];
            }
        }

        return 0;
    }

    private static function count(mixed $value): int
    {
        return is_int($value) || is_float($value) ? max(5, min(self::MAX_COUNT, (int) $value)) : self::DEFAULT_COUNT;
    }
}
