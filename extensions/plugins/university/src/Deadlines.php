<?php

declare(strict_types=1);

namespace CmsUniversity;

use Cms\Extension\Api\PluginContext;

/**
 * The university_deadlines() Twig function behind the university/deadlines
 * block (ADR-043): programmes whose application deadline is today or later
 * in the site's time zone, the soonest first, optionally of one level.
 */
final class Deadlines
{
    public const int DEFAULT_COUNT = 5;

    /**
     * university_deadlines(attrs, language).
     *
     * @return array<string, mixed>
     */
    public function deadlines(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $content = $context->content();
        $count = is_int($attrs['count'] ?? null) || is_float($attrs['count'] ?? null) ? max(1, min(Finder::MAX_COUNT, (int) $attrs['count'])) : self::DEFAULT_COUNT;
        $t = new Texts($context, $language);
        $where = ['deadline' => ['gte' => Display::today($context)]];
        $slug = is_string($attrs['level'] ?? null) ? trim($attrs['level']) : '';
        if ($slug !== '') {
            $level = null;
            foreach ($content->terms(Schema::LEVEL, $language) as $term) {
                if ($term['slug'] === $slug) {
                    $level = $term['uuid'];
                }
            }
            if ($level === null) {
                return ['id' => 'university-deadlines', 'programmes' => [], 'text' => ['list' => $t('university.block.deadlines'), 'empty' => $t('university.deadlines.empty'), 'deadline' => $t('university.programme.deadline')]];
            }
            $where['taxonomy:' . Schema::LEVEL] = $level;
        }
        $result = $content->query(Schema::PROGRAMME, $language, $where, 'deadline', $count);
        $programmes = [];
        foreach ($result['items'] as $item) {
            $programme = ProgrammeView::from($item);
            $programmes[] = [
                'title' => $programme->title,
                'url' => Display::url($context, $programme->url),
                'deadline' => Display::date($context, $programme->deadline, $language),
                'deadline_iso' => $programme->deadline,
                'level' => implode($language === 'ar' ? '، ' : ', ', Display::termNames($context, Schema::LEVEL, $language, $programme->terms[Schema::LEVEL] ?? [])),
            ];
        }

        return [
            'id' => 'university-deadlines',
            'programmes' => $programmes,
            'text' => [
                'list' => $t('university.block.deadlines'),
                'empty' => $t('university.deadlines.empty'),
                'deadline' => $t('university.programme.deadline'),
            ],
        ];
    }
}
