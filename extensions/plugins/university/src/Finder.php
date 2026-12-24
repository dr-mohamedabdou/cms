<?php

declare(strict_types=1);

namespace CmsUniversity;

use Cms\Extension\Api\PluginContext;

/**
 * The university_finder() Twig function behind the
 * university/programme_finder block (ADR-043): programmes by title, narrowed
 * by the block's academic unit and, from the visitor's GET form, by text or
 * programme code, academic unit (with the units under it), level, study
 * mode and language of instruction, and paged. The form's values are read
 * with Visitor::query(), checked against the choices offered, and printed
 * back escaped by the template.
 */
final class Finder
{
    /** Query-string parameters of the form. */
    public const string TEXT = 'q';
    public const string UNIT = 'unit';
    public const string LEVEL = 'level';
    public const string MODE = 'mode';
    public const string LANGUAGE = 'lang';
    public const string PAGE = 'programmes_page';

    public const int DEFAULT_COUNT = 20;
    public const int MAX_COUNT = 50;

    /** A list condition takes at most 50 values (ADR-038). */
    private const int MAX_TERMS = 50;

    /**
     * university_finder(attrs, language).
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

        $units = $content->terms(Schema::UNIT, $language);
        $slug = is_string($attrs['unit'] ?? null) ? trim($attrs['unit']) : '';
        $root = null;
        foreach ($units as $term) {
            if ($slug !== '' && $term['slug'] === $slug) {
                $root = $term;
            }
        }
        $scope = $root === null ? null : self::subtree($units, $root['uuid']);
        $offered = $scope === null ? $units : array_values(array_filter($units, static fn(array $term): bool => in_array($term['uuid'], $scope, true)));
        $unit = strtolower($visitor->query(self::UNIT));
        $unit = in_array($unit, array_column($offered, 'uuid'), true) ? $unit : '';
        $levels = $content->terms(Schema::LEVEL, $language);
        $level = strtolower($visitor->query(self::LEVEL));
        $level = in_array($level, array_column($levels, 'uuid'), true) ? $level : '';
        $mode = $visitor->query(self::MODE);
        $mode = isset(Schema::MODES[$mode]) ? $mode : '';
        $studyLanguage = $visitor->query(self::LANGUAGE);
        $studyLanguage = isset(Schema::LANGUAGES[$studyLanguage]) ? $studyLanguage : '';
        $text = mb_substr(trim($visitor->query(self::TEXT)), 0, 100);

        $where = [];
        $filter = $unit !== '' ? self::subtree($units, $unit) : $scope;
        if ($filter !== null) {
            $where['taxonomy:' . Schema::UNIT] = array_slice($filter, 0, self::MAX_TERMS);
        }
        if ($level !== '') {
            $where['taxonomy:' . Schema::LEVEL] = $level;
        }
        if ($mode !== '') {
            $where['modes'] = $mode;
        }
        if ($studyLanguage !== '') {
            $where['languages'] = $studyLanguage;
        }
        $page = ctype_digit($visitor->query(self::PAGE)) ? max(1, (int) $visitor->query(self::PAGE)) : 1;
        $result = ['items' => [], 'total' => 0];
        // A programme code finds its programme; otherwise the text is searched in titles and summaries.
        if ($text !== '' && preg_match('/^[\p{L}\p{N}._\/ -]{1,32}$/uD', $text) === 1) {
            $result = $content->query(Schema::PROGRAMME, $language, $where + ['code' => $text], 'title', $count, ($page - 1) * $count);
        }
        if ($result['total'] === 0) {
            $result = $content->query(Schema::PROGRAMME, $language, $where, 'title', $count, ($page - 1) * $count, $text);
        }

        $today = Display::today($context);
        $programmes = [];
        foreach ($result['items'] as $item) {
            $programme = ProgrammeView::from($item);
            $programmes[] = [
                'title' => $programme->title,
                'url' => Display::url($context, $programme->url),
                'excerpt' => $programme->excerpt,
                'code' => $programme->code,
                'level' => implode($language === 'ar' ? '، ' : ', ', Display::termNames($context, Schema::LEVEL, $language, $programme->terms[Schema::LEVEL] ?? [])),
                'duration' => Display::duration($context, $language, $programme),
                'modes' => implode($language === 'ar' ? '، ' : ', ', array_map(static fn(string $value): string => $t('university.mode.' . $value), $programme->modes)),
                'deadline' => $programme->deadline !== '' && !$programme->closed($today) ? Display::date($context, $programme->deadline, $language) : '',
            ];
        }
        $state = array_filter([self::TEXT => $text, self::UNIT => $unit, self::LEVEL => $level, self::MODE => $mode, self::LANGUAGE => $studyLanguage], static fn(string $v): bool => $v !== '');
        $path = $visitor->path();
        $action = $visitor->url($path === '' ? '/' : $path);
        $link = static fn(array $parameters): string => $action . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
        $pages = max(1, (int) ceil($result['total'] / $count));
        $depth = $root === null ? 0 : $root['depth'];
        $modes = [];
        foreach (array_keys(Schema::MODES) as $value) {
            $modes[] = ['value' => $value, 'label' => $t('university.mode.' . $value)];
        }
        $languages = [];
        foreach (array_keys(Schema::LANGUAGES) as $value) {
            $languages[] = ['value' => $value, 'label' => $t('university.language.' . $value)];
        }

        return [
            'id' => 'university-finder',
            'programmes' => $programmes,
            'total' => $result['total'],
            'form' => [
                'action' => $action,
                'text' => $text,
                'unit' => $unit,
                'units' => array_map(static fn(array $term): array => ['uuid' => $term['uuid'], 'label' => str_repeat('— ', max(0, $term['depth'] - $depth)) . $term['name']], $offered),
                'level' => $level,
                'levels' => array_map(static fn(array $term): array => ['uuid' => $term['uuid'], 'label' => $term['name']], $levels),
                'mode' => $mode,
                'modes' => $modes,
                'language' => $studyLanguage,
                'languages' => $languages,
                'filtered' => $state !== [],
            ],
            'pages' => $pages,
            'page' => min($page, $pages),
            'previous' => $page > 1 ? $link($state + ($page > 2 ? [self::PAGE => (string) ($page - 1)] : [])) : null,
            'next' => $page < $pages ? $link($state + [self::PAGE => (string) ($page + 1)]) : null,
            'text' => [
                'search' => $t('university.finder.label'),
                'text' => $t('university.finder.text'),
                'text_hint' => $t('university.finder.text_hint'),
                'unit' => $t('university.finder.unit'),
                'any_unit' => $t('university.finder.any_unit'),
                'level' => $t('university.finder.level'),
                'any_level' => $t('university.finder.any_level'),
                'mode' => $t('university.finder.mode'),
                'any_mode' => $t('university.finder.any_mode'),
                'language' => $t('university.finder.language'),
                'any_language' => $t('university.finder.any_language'),
                'submit' => $t('university.finder.submit'),
                'clear' => $t('university.finder.clear'),
                'results' => $t('university.finder.results', ['count' => $result['total']]),
                'empty' => $t('university.finder.empty'),
                'list' => $t('university.block.programme_finder'),
                'code' => $t('university.programme.code'),
                'programme_level' => $t('university.programme.level'),
                'duration' => $t('university.programme.duration'),
                'modes' => $t('university.programme.modes'),
                'apply_by' => $t('university.programme.deadline'),
                'pages' => $t('university.pages'),
                'previous' => $t('university.previous'),
                'next' => $t('university.next'),
                'page' => $t('university.page', ['page' => min($page, $pages), 'pages' => $pages]),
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
