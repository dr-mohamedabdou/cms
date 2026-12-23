<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * The directory_people() Twig function behind the directory/people block
 * (ADR-039): people by sort name, narrowed by the block's department and,
 * from the visitor's GET form, by name, department and first letter, and
 * paged. The form's values are read with Visitor::query() and printed back
 * escaped by the template.
 */
final class People
{
    /** Query-string parameters of the search form. */
    public const string NAME = 'q';
    public const string LETTER = 'letter';
    public const string UNIT = 'unit';
    public const string PAGE = 'people_page';

    public const int DEFAULT_COUNT = 20;
    public const int MAX_COUNT = 50;

    /** The letters offered for each language; a letter matches sort names from it up to the next one. */
    public const array ALPHABETS = [
        'en' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z'],
        'ar' => ['ا', 'ب', 'ت', 'ث', 'ج', 'ح', 'خ', 'د', 'ذ', 'ر', 'ز', 'س', 'ش', 'ص', 'ض', 'ط', 'ظ', 'ع', 'غ', 'ف', 'ق', 'ك', 'ل', 'م', 'ن', 'ه', 'و', 'ي'],
    ];

    /**
     * Where a letter's range starts when that is not the letter itself:
     * names may begin with alef with hamza or madda (أ إ آ), which sort
     * before plain alef, from hamza on.
     */
    public const array FROM = ['ا' => 'ء'];

    /**
     * directory_people(attrs, language).
     *
     * @return array<string, mixed>
     */
    public function people(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $visitor = $context->visitor();
        $privacy = Privacy::of($context);
        $count = self::count($attrs['count'] ?? null);
        $withForm = ($attrs['hide_search'] ?? false) !== true;

        $units = Units::load($context, $language);
        $scope = $units->subtree(PersonView::reference($attrs['unit'] ?? null));
        $chosen = $withForm ? PersonView::reference($visitor->query(self::UNIT)) : null;
        $chosen = $chosen !== null && ($scope === null || in_array($chosen, $scope, true)) && $units->has($chosen) ? $chosen : null;
        $name = $withForm ? trim($visitor->query(self::NAME)) : '';
        $alphabet = self::alphabet($language);
        $letter = $withForm ? $visitor->query(self::LETTER) : '';
        $letter = in_array($letter, $alphabet, true) ? $letter : '';

        $where = [];
        $filter = $chosen !== null ? $units->subtree($chosen) : $scope;
        if ($filter !== null) {
            // A list condition takes at most 50 values: a department with more sub-units lists the first 50.
            $where['unit'] = array_slice($filter, 0, 50);
        }
        if ($letter !== '') {
            $next = $alphabet[array_search($letter, $alphabet, true) + 1] ?? null;
            $from = self::FROM[$letter] ?? $letter;
            $where['sort_name'] = $next === null ? ['gte' => $from] : ['gte' => $from, 'lt' => $next];
        }
        $page = max(1, (int) (ctype_digit($visitor->query(self::PAGE)) ? $visitor->query(self::PAGE) : '1'));
        $result = ['items' => [], 'total' => 0];
        if ($filter !== []) {
            $result = $context->content()->query(Schema::PERSON, $language, $where, 'sort_name', $count, ($page - 1) * $count, $name);
        }

        $people = [];
        foreach ($result['items'] as $item) {
            $person = PersonView::from($item, $privacy);
            $unit = $person->unit !== null ? $units->get($person->unit) : null;
            $people[] = Display::person($context, $person, $unit);
        }
        $state = array_filter([self::NAME => $name, self::UNIT => $chosen ?? '', self::LETTER => $letter], static fn(string $v): bool => $v !== '');
        $path = $visitor->path();
        $link = static fn(array $parameters): string => $visitor->url($path === '' ? '/' : $path) . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $pages = max(1, (int) ceil($result['total'] / $count));
        $id = 'directory-people';

        return [
            'id' => $id,
            'people' => $people,
            'total' => $result['total'],
            'form' => $withForm ? [
                'action' => $visitor->url($path === '' ? '/' : $path),
                'name' => $name,
                'unit' => $chosen ?? '',
                'units' => array_map(static fn(UnitView $u): array => ['uuid' => $u->uuid, 'label' => str_repeat('— ', max(0, $u->depth)) . $u->title], $units->within($scope)),
                'letters' => array_map(static fn(string $l): array => ['letter' => $l, 'url' => $link(array_filter([self::UNIT => $chosen ?? '', self::LETTER => $l])), 'current' => $l === $letter], $alphabet),
                'letter' => $letter,
                'all' => $link(array_filter([self::UNIT => $chosen ?? ''])),
                'filtered' => $state !== [],
            ] : null,
            'pages' => $pages,
            'page' => min($page, $pages),
            'previous' => $page > 1 ? $link($state + ($page > 2 ? [self::PAGE => (string) ($page - 1)] : [])) : null,
            'next' => $page < $pages ? $link($state + [self::PAGE => (string) ($page + 1)]) : null,
            'text' => [
                'search' => self::t($context, $language, 'directory.search.label'),
                'name' => self::t($context, $language, 'directory.search.name'),
                'unit' => self::t($context, $language, 'directory.search.unit'),
                'any_unit' => self::t($context, $language, 'directory.search.any_unit'),
                'submit' => self::t($context, $language, 'directory.search.submit'),
                'clear' => self::t($context, $language, 'directory.search.clear'),
                'letters' => self::t($context, $language, 'directory.search.letters'),
                'all' => self::t($context, $language, 'directory.search.all'),
                'results' => self::t($context, $language, 'directory.search.results', ['count' => $result['total']]),
                'empty' => self::t($context, $language, 'directory.search.empty'),
                'list' => self::t($context, $language, 'directory.block.people'),
                'pages' => self::t($context, $language, 'directory.pages'),
                'previous' => self::t($context, $language, 'directory.previous'),
                'next' => self::t($context, $language, 'directory.next'),
                'page' => self::t($context, $language, 'directory.page', ['page' => min($page, $pages), 'pages' => $pages]),
                'email' => self::t($context, $language, 'directory.profile.email'),
                'phone' => self::t($context, $language, 'directory.profile.phone'),
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function alphabet(string $language): array
    {
        return self::ALPHABETS[$language] ?? self::ALPHABETS['en'];
    }

    private static function count(mixed $value): int
    {
        return is_int($value) || is_float($value) ? max(5, min(self::MAX_COUNT, (int) $value)) : self::DEFAULT_COUNT;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private static function t(PluginContext $context, string $language, string $key, array $parameters = []): string
    {
        return $context->translate($key, $parameters, $language);
    }
}
