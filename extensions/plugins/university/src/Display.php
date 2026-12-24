<?php

declare(strict_types=1);

namespace CmsUniversity;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see of a programme or a course (ADR-043): the Twig
 * functions behind the details and study plan blocks, the blocks placed on
 * their pages, the line on list cards and the structured data.
 */
final class Display
{
    /** Most courses a study plan shows, over all its periods. */
    public const int MAX_PLAN_COURSES = 120;

    /**
     * university_programme(uuid, language): a programme's key facts,
     * requirements, outcomes, tuition and how to apply.
     *
     * @return array<string, mixed>|null
     */
    public function programme(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::PROGRAMME) {
            return null;
        }
        $programme = ProgrammeView::from($item);
        $language = self::language($context, $language ?? $programme->language);
        $t = new Texts($context, $language);
        $closed = $programme->closed(self::today($context));
        $showTuition = $context->settings()->get('show_tuition') !== false;

        return [
            'id' => 'university-programme-' . substr($programme->uuid, 0, 8),
            'code' => $programme->code,
            'award' => $programme->award,
            'level' => self::join($language, self::termNames($context, Schema::LEVEL, $language, $programme->terms[Schema::LEVEL] ?? [])),
            'unit' => self::join($language, self::termNames($context, Schema::UNIT, $language, $programme->terms[Schema::UNIT] ?? [])),
            'duration' => self::duration($context, $language, $programme),
            'credits' => $programme->credits === null ? '' : $t('university.credits', ['count' => $programme->credits]),
            'modes' => self::join($language, array_map(static fn(string $mode): string => $t('university.mode.' . $mode), $programme->modes)),
            'languages' => self::join($language, array_map(static fn(string $code): string => $t('university.language.' . $code), $programme->languages)),
            'campus' => $programme->campus,
            'accreditation' => $programme->accreditation,
            'requirements' => $programme->requirements,
            'outcomes' => $programme->outcomes,
            'tuition' => $showTuition ? array_map(static fn(array $fee): array => [
                'label' => $fee['label'],
                'amount' => self::amount($context, $language, $fee['amount']),
                'period' => $fee['period'] === '' ? '' : $t('university.period.' . $fee['period']),
            ], $programme->tuition) : [],
            'intakes' => self::join($language, array_map(static fn(string $month): string => $t('university.month.' . $month), $programme->intakes)),
            'deadline' => self::date($context, $programme->deadline, $language),
            'deadline_iso' => $programme->deadline,
            'closed' => $closed,
            'apply' => $closed ? '' : $programme->applyUrl,
            'email' => $programme->email,
            'phone' => $programme->phone,
            'phone_link' => preg_replace('/[^0-9+]/', '', $programme->phone) ?? '',
            'text' => [
                'heading' => $t('university.programme.heading'),
                'code' => $t('university.programme.code'),
                'award' => $t('university.programme.award'),
                'level' => $t('university.programme.level'),
                'unit' => $t('university.programme.unit'),
                'duration' => $t('university.programme.duration'),
                'credits' => $t('university.programme.credits'),
                'modes' => $t('university.programme.modes'),
                'languages' => $t('university.programme.languages'),
                'campus' => $t('university.programme.campus'),
                'accreditation' => $t('university.programme.accreditation'),
                'requirements' => $t('university.programme.requirements'),
                'outcomes' => $t('university.programme.outcomes'),
                'tuition' => $t('university.programme.tuition'),
                'fee' => $t('university.programme.fee'),
                'amount' => $t('university.programme.amount'),
                'how_to_apply' => $t('university.programme.how_to_apply'),
                'intakes' => $t('university.programme.intakes'),
                'deadline' => $t('university.programme.deadline'),
                'closed' => $t('university.programme.closed'),
                'apply' => $t('university.programme.apply'),
                'new_window' => $t('university.new_window'),
                'email' => $t('university.programme.email'),
                'phone' => $t('university.programme.phone'),
            ],
        ];
    }

    /**
     * university_study_plan(uuid, language): the programme's periods with
     * their live, public courses (code, title, credit hours) and each
     * period's credit total. Courses that are not live are left out.
     *
     * @return array<string, mixed>|null
     */
    public function studyPlan(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::PROGRAMME) {
            return null;
        }
        $programme = ProgrammeView::from($item);
        $language = self::language($context, $language ?? $programme->language);
        $t = new Texts($context, $language);
        // One lookup for the plan's courses: the first 200 distinct ones are enough for the 120 shown.
        $uuids = [];
        foreach ($programme->plan as $row) {
            foreach ($row['courses'] as $courseUuid) {
                $uuids[$courseUuid] = true;
            }
        }
        $live = $context->content()->liveMany(array_slice(array_keys($uuids), 0, 200));
        $periods = [];
        $shown = 0;
        $index = 0;
        foreach ($programme->plan as $row) {
            $courses = [];
            $total = 0.0;
            foreach ($row['courses'] as $courseUuid) {
                if ($shown >= self::MAX_PLAN_COURSES) {
                    break 2;
                }
                $found = $live[$courseUuid] ?? null;
                if ($found === null || ($found['type'] ?? null) !== Schema::COURSE) {
                    continue;
                }
                $course = CourseView::from($found);
                $courses[] = [
                    'code' => $course->code,
                    'title' => $course->title,
                    'url' => self::url($context, $course->url),
                    'credits' => $course->credits === null ? '' : self::number($context, $language, $course->credits),
                ];
                $total += $course->credits ?? 0.0;
                $shown++;
            }
            $index++;
            $periods[] = [
                'id' => 'university-plan-' . substr($programme->uuid, 0, 8) . '-' . $index,
                'period' => $row['period'],
                'courses' => $courses,
                'total' => self::number($context, $language, $total),
            ];
        }
        if ($periods === []) {
            return null;
        }

        return [
            'id' => 'university-plan-' . substr($programme->uuid, 0, 8),
            'periods' => $periods,
            'text' => [
                'heading' => $t('university.plan.heading'),
                'code' => $t('university.course.code'),
                'course' => $t('university.plan.course'),
                'credits' => $t('university.course.credits'),
                'total' => $t('university.plan.total'),
                'none' => $t('university.plan.none'),
            ],
        ];
    }

    /**
     * university_course(uuid, language): a course's code, hours and its
     * live, public prerequisites.
     *
     * @return array<string, mixed>|null
     */
    public function course(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::COURSE) {
            return null;
        }
        $course = CourseView::from($item);
        $language = self::language($context, $language ?? $course->language);
        $t = new Texts($context, $language);
        $prerequisites = [];
        foreach ($context->content()->liveMany($course->prerequisites) as $found) {
            if (($found['type'] ?? null) === Schema::COURSE) {
                $view = CourseView::from($found);
                $prerequisites[] = ['code' => $view->code, 'title' => $view->title, 'url' => self::url($context, $view->url)];
            }
        }
        $number = static fn(?float $value): string => $value === null ? '' : self::number($context, $language, $value);

        return [
            'id' => 'university-course-' . substr($course->uuid, 0, 8),
            'code' => $course->code,
            'credits' => $number($course->credits),
            'lecture' => $number($course->lecture),
            'practical' => $number($course->practical),
            'prerequisites' => $prerequisites,
            'text' => [
                'heading' => $t('university.course.heading'),
                'code' => $t('university.course.code'),
                'credits' => $t('university.course.credits'),
                'lecture' => $t('university.course.lecture'),
                'practical' => $t('university.course.practical'),
                'prerequisites' => $t('university.course.prerequisites'),
                'none' => $t('university.course.no_prerequisites'),
            ],
        ];
    }

    /**
     * Filter content.render.blocks: on a programme's page the details come
     * first and the study plan last; on a course's page the details come
     * first. A details or plan block already in the body is told which page
     * it is on instead.
     *
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item = null): array
    {
        if ($item === null) {
            return $blocks;
        }
        $names = match ($item['type']) {
            Schema::PROGRAMME => [Blocks\ProgrammeDetailsBlock::NAME, Blocks\StudyPlanBlock::NAME],
            Schema::COURSE => [Blocks\CourseDetailsBlock::NAME],
            default => [],
        };
        if ($names === []) {
            return $blocks;
        }
        $placed = [];
        foreach ($blocks as $i => $block) {
            $name = is_array($block) ? ($block['type'] ?? null) : null;
            if (is_array($block) && in_array($name, $names, true)) {
                $block['attrs'] = ['item' => $item['uuid']];
                $blocks[$i] = $block;
                $placed[$name] = true;
            }
        }
        if (!isset($placed[$names[0]])) {
            array_unshift($blocks, ['type' => $names[0], 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []]);
        }
        if (isset($names[1]) && !isset($placed[$names[1]])) {
            $blocks[] = ['type' => $names[1], 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []];
        }

        return $blocks;
    }

    /**
     * Filter seo.structured_data: a schema.org EducationalOccupationalProgram
     * on a programme's page and a Course on a course's page.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $nodes, PluginContext $context, array $item): array
    {
        if ($item['type'] !== Schema::PROGRAMME && $item['type'] !== Schema::COURSE) {
            return $nodes;
        }
        $found = $context->content()->find($item['uuid']);
        if ($found === null) {
            return $nodes;
        }
        $site = $context->site();
        $provider = ['@type' => 'CollegeOrUniversity', 'name' => $site->name, 'url' => $site->url('/')];
        $nodes[] = $item['type'] === Schema::PROGRAMME
            ? self::programmeNode($context, ProgrammeView::from($found), $item, $provider)
            : self::courseNode($context, CourseView::from($found), $item, $provider);

        return $nodes;
    }

    /**
     * Hook theme.card_meta: a programme's level, duration and deadline; a
     * course's code and credit hours.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        $type = $item['type'] ?? null;
        if ($type === Schema::PROGRAMME) {
            // A theme's list entry carries fields but not terms: the level comes from the item.
            if (!isset($item['terms']) && is_string($item['uuid'] ?? null)) {
                $item['terms'] = ProgrammeView::map($context->content()->live($item['uuid'])['terms'] ?? null);
            }
            $programme = ProgrammeView::from($item);
            $language = self::language($context, $programme->language);
            $deadline = $programme->deadline !== '' && !$programme->closed(self::today($context)) ? self::date($context, $programme->deadline, $language) : '';
            $parts = [
                ...self::termNames($context, Schema::LEVEL, $language, $programme->terms[Schema::LEVEL] ?? []),
                self::duration($context, $language, $programme),
                $deadline === '' ? '' : self::t($context, $language, 'university.card.apply_by', ['date' => $deadline]),
            ];
        } elseif ($type === Schema::COURSE) {
            $course = CourseView::from($item);
            $language = self::language($context, $course->language);
            $parts = [
                $course->code,
                $course->credits === null ? '' : self::t($context, $language, 'university.credits', ['count' => $course->credits]),
            ];
        } else {
            return '';
        }
        $parts = array_filter($parts, static fn(string $part): bool => $part !== '');
        if ($parts === []) {
            return '';
        }

        return '<p class="card-subtitle text-body-secondary small mb-2 university-card-meta">' . htmlspecialchars(implode(' · ', $parts), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }

    /**
     * @param array{uuid: string, type: string, language: string, url: string} $item
     * @param array<string, string> $provider
     *
     * @return array<string, mixed>
     */
    private static function programmeNode(PluginContext $context, ProgrammeView $programme, array $item, array $provider): array
    {
        $language = $item['language'];
        $node = [
            '@type' => 'EducationalOccupationalProgram',
            'name' => $programme->title,
            'url' => $item['url'],
            'provider' => $provider,
        ];
        if ($programme->excerpt !== '') {
            $node['description'] = $programme->excerpt;
        }
        if ($programme->code !== '') {
            $node['identifier'] = $programme->code;
        }
        if ($programme->award !== '') {
            $node['educationalCredentialAwarded'] = $programme->award;
        }
        $levels = self::termNames($context, Schema::LEVEL, $language, $programme->terms[Schema::LEVEL] ?? []);
        if ($levels !== []) {
            $node['educationalLevel'] = $levels[0];
        }
        $iso = self::isoDuration($programme);
        if ($iso !== '') {
            $node['timeToComplete'] = $iso;
        }
        if ($programme->credits !== null) {
            $node['numberOfCredits'] = $programme->credits;
        }
        if ($programme->modes !== []) {
            $node['educationalProgramMode'] = array_map(static fn(string $mode): string => Schema::MODES[$mode][2], $programme->modes);
        }
        $languages = array_values(array_filter($programme->languages, static fn(string $code): bool => $code !== 'other'));
        if ($languages !== []) {
            $node['inLanguage'] = $languages;
        }
        if ($programme->requirements !== []) {
            $node['programPrerequisites'] = array_map(static fn(array $row): string => $row['requirement'], $programme->requirements);
        }
        if ($programme->deadline !== '') {
            $node['applicationDeadline'] = $programme->deadline;
        }
        if ($programme->outcomes !== []) {
            $node['occupationalCategory'] = $programme->outcomes;
        }
        if ($context->settings()->get('show_tuition') !== false && $programme->tuition !== []) {
            $currency = self::currency($context);
            $node['offers'] = array_map(static function (array $fee) use ($currency): array {
                $offer = ['@type' => 'Offer', 'name' => $fee['label'], 'price' => $fee['amount'], 'category' => 'Tuition'];
                if ($currency !== '') {
                    $offer['priceCurrency'] = $currency;
                }

                return $offer;
            }, $programme->tuition);
        }

        return $node;
    }

    /**
     * @param array{uuid: string, type: string, language: string, url: string} $item
     * @param array<string, string> $provider
     *
     * @return array<string, mixed>
     */
    private static function courseNode(PluginContext $context, CourseView $course, array $item, array $provider): array
    {
        $node = [
            '@type' => 'Course',
            'name' => $course->title,
            'url' => $item['url'],
            'provider' => $provider,
        ];
        if ($course->excerpt !== '') {
            $node['description'] = $course->excerpt;
        }
        if ($course->code !== '') {
            $node['courseCode'] = $course->code;
        }
        if ($course->credits !== null) {
            $node['numberOfCredits'] = floor($course->credits) === $course->credits ? (int) $course->credits : $course->credits;
        }
        $prerequisites = [];
        foreach ($context->content()->liveMany($course->prerequisites) as $found) {
            if (($found['type'] ?? null) === Schema::COURSE) {
                $view = CourseView::from($found);
                $prerequisite = ['@type' => 'Course', 'name' => $view->title, 'url' => $context->site()->url($view->url)];
                if ($view->code !== '') {
                    $prerequisite['courseCode'] = $view->code;
                }
                $prerequisites[] = $prerequisite;
            }
        }
        if ($prerequisites !== []) {
            $node['coursePrerequisites'] = $prerequisites;
        }

        return $node;
    }

    /**
     * Values joined with the language's comma.
     *
     * @param array<string> $values
     */
    public static function join(string $language, array $values): string
    {
        return implode($language === 'ar' ? '، ' : ', ', $values);
    }

    /** An ISO 8601 duration for years or months; "" for semesters or none. */
    public static function isoDuration(ProgrammeView $programme): string
    {
        return match (true) {
            $programme->duration === null => '',
            $programme->unit === 'years' => 'P' . $programme->duration . 'Y',
            $programme->unit === 'months' => 'P' . $programme->duration . 'M',
            default => '',
        };
    }

    /** The site's date today (YYYY-MM-DD), against which deadlines are read. */
    public static function today(PluginContext $context): string
    {
        return $context->clock()->now()->setTimezone(new \DateTimeZone($context->site()->timezone))->format('Y-m-d');
    }

    /** The currency code from the settings, or "" to show amounts alone. */
    public static function currency(PluginContext $context): string
    {
        $currency = $context->settings()->get('currency');

        return is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : '';
    }

    /** An amount in the language's digits, with the currency code when one is set. */
    public static function amount(PluginContext $context, string $language, float $amount): string
    {
        $currency = self::currency($context);

        return self::t($context, $language, $currency === '' ? 'university.amount' : 'university.amount_currency', ['amount' => $amount, 'currency' => $currency]);
    }

    /** A number in the language's digits. */
    public static function number(PluginContext $context, string $language, float $value): string
    {
        return self::t($context, $language, 'university.amount', ['amount' => $value]);
    }

    /** The duration as words, or "" when none is given. */
    public static function duration(PluginContext $context, string $language, ProgrammeView $programme): string
    {
        if ($programme->unit === '' || $programme->duration === null) {
            return '';
        }

        return self::t($context, $language, 'university.duration.' . $programme->unit, ['count' => $programme->duration]);
    }

    /**
     * The names of the terms, in the taxonomy's order.
     *
     * @param list<string> $uuids
     *
     * @return list<string>
     */
    public static function termNames(PluginContext $context, string $taxonomy, string $language, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        $names = [];
        foreach ($context->content()->terms($taxonomy, $language) as $term) {
            if (in_array($term['uuid'], $uuids, true)) {
                $names[] = $term['name'];
            }
        }

        return $names;
    }

    /** A date (YYYY-MM-DD) in the language's long style, or "". */
    public static function date(PluginContext $context, string $date, string $language): string
    {
        if ($date === '') {
            return '';
        }
        try {
            $value = new \DateTimeImmutable($date . ' 12:00', new \DateTimeZone($context->site()->timezone));
        } catch (\Exception) {
            return '';
        }

        return $context->formatDate($value, $language, 'long');
    }

    /** A site path as an address with the base path; other values unchanged. */
    public static function url(PluginContext $context, string $path): string
    {
        return str_starts_with($path, '/') && !str_starts_with($path, '//') ? $context->visitor()->url($path) : $path;
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }

    /**
     * @param array<string, int|float|string> $parameters
     */
    public static function t(PluginContext $context, string $language, string $key, array $parameters = []): string
    {
        return $context->translate($key, $parameters, $language);
    }
}
