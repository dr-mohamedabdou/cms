<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\University;

use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Database\Row;
use Cms\Foundation\Paths;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Frontend\PageCache;
use Cms\Routing\UrlPathRepository;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\Group;

/**
 * Phase 24 exit criterion (ADR-043): with 5,000 programmes in 200 academic
 * units (ten faculties of nineteen departments each) and five levels, and
 * 20,000 courses, these uncached pages stay within the 250 ms budget: the
 * finder's first page, a deep page, a faculty with its departments, a
 * level, a study mode, a language, a programme code, a text search, all
 * filters together, the deadlines block, a programme's page with a study
 * plan of 120 courses (the most a plan shows) and a course's page.
 * Terms are created through the term service; programmes and courses are
 * inserted in SQL in the shape a probe item was stored in. Each request is
 * timed three times and the fastest counts.
 */
#[Group('performance')]
final class UniversityPerformanceTest extends ExtensionTestCase
{
    private const float BUDGET_MS = 250.0;

    private const int PROGRAMMES = 5000;

    private const int COURSES = 20000;

    private const array MODES = [['full_time'], ['full_time', 'evening'], ['part_time'], ['blended', 'online'], ['evening']];

    private const array LANGUAGES = [['en'], ['ar'], ['ar', 'en']];

    public function testTheFinderDeadlinesAndPagesStayWithinBudget(): void
    {
        $this->placePlugin(self::MODULES . '/university');
        $this->plugins()->install('university');
        $this->plugins()->activate('university');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->actAs(null);

        $units = $this->terms('academic_unit', 10, 19);
        self::assertCount(200, $units);
        $levels = $this->terms('study_level', 5, 0);
        $courses = $this->courses();
        self::assertSame(self::COURSES + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('uni_course'))->count());
        $this->programmes($units, $levels, $courses);
        self::assertSame(self::PROGRAMMES + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('uni_programme'))->count());

        $this->publish('page', ['title' => 'Study', 'slug' => 'study', 'blocks' => [['type' => 'university/programme_finder', 'attrs' => ['count' => 20]]]]);
        $this->publish('page', ['title' => 'Deadlines', 'slug' => 'deadlines', 'blocks' => [['type' => 'university/deadlines', 'attrs' => ['count' => 10]]]]);
        $cache = $this->service(PageCache::class);
        $visitor = $this->client();
        $requests = [
            'finder, first page' => ['/study', '5,001 programmes found.'],
            'finder, page 200' => ['/study?programmes_page=200', 'university-finder-entry'],
            'faculty and departments' => ['/study?unit=' . $units[0], '500 programmes found.'],
            'level' => ['/study?level=' . $levels[1], '1,000 programmes found.'],
            'study mode' => ['/study?mode=evening', 'university-finder-entry'],
            'language' => ['/study?lang=ar', 'university-finder-entry'],
            'programme code' => ['/study?q=PRG-01234', '1 programme found.'],
            'text search' => ['/study?q=' . rawurlencode('nursing'), 'university-finder-entry'],
            'all filters' => ['/study?q=' . rawurlencode('science') . '&unit=' . $units[20] . '&level=' . $levels[0] . '&mode=full_time&lang=en', 'university-finder'],
            'deadlines' => ['/deadlines', 'university-deadlines'],
            'programme with 120 courses' => ['/programme/programme-1234', 'Course 00119'],
            'course page' => ['/courses/course-5', 'Course 00004'],
        ];
        $timings = [];
        foreach ($requests as $name => [$path, $expect]) {
            $timings[$name] = $this->best(static function () use ($visitor, $path, $expect, $name): void {
                $response = $visitor->get($path);
                $body = (string) $response->getBody();
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString($expect, $body, $name);
            }, $cache);
        }
        $page = (string) $visitor->get('/programme/programme-1234')->getBody();
        self::assertSame(120, substr_count($page, '<td class="text-nowrap" dir="ltr">CRS-'), 'The plan shows its 120 courses.');

        fwrite(STDERR, "\nUniversity with 5,000 programmes and 20,000 courses (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $name));
        }
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /**
     * Top-level terms, each with children, created through the term service.
     *
     * @return list<string> UUIDs: each top-level term, then its children
     */
    private function terms(string $taxonomy, int $top, int $children): array
    {
        $terms = $this->service(TermService::class);
        $uuids = [];
        for ($a = 0; $a < $top; ++$a) {
            $parent = $terms->create($taxonomy, 'en', ['name' => $taxonomy . ' ' . $a, 'slug' => strtr($taxonomy, '_', '-') . '-' . $a])->uuid;
            $uuids[] = $parent;
            for ($b = 0; $b < $children; ++$b) {
                $uuids[] = $terms->create($taxonomy, 'en', ['name' => $taxonomy . ' ' . $a . '.' . $b, 'slug' => strtr($taxonomy, '_', '-') . '-' . $a . '-' . $b, 'parent' => $parent])->uuid;
            }
        }

        return $uuids;
    }

    /**
     * 20,000 published courses; course i (from 1) requires course i - 1.
     *
     * @return list<string> their UUIDs, in order
     */
    private function courses(): array
    {
        $uuids = [];
        for ($i = 0; $i < self::COURSES; ++$i) {
            $uuids[] = $this->uuid();
        }
        $rows = [];
        foreach ($uuids as $i => $uuid) {
            $code = sprintf('CRS-%05d', $i);
            $rows[] = [
                'uuid' => $uuid,
                'slug' => 'course-' . $i,
                'title' => sprintf('Course %05d', $i),
                'excerpt' => 'Course number ' . $i . '.',
                'fields' => ['code' => $code, 'credits' => 3, 'lecture_hours' => 2, 'practical_hours' => 2, 'prerequisites' => $i > 0 ? [$uuids[$i - 1]] : []],
                'index' => [['code', 0, 'value_string', $code]],
                'terms' => [],
            ];
        }
        $this->insert('uni_course', ['code' => 'PROBE-1'], $rows);

        return $uuids;
    }

    /**
     * 5,000 published programmes, 25 in each academic unit, a fifth at each
     * level, with deadlines spread over the next and the last 100 days; each
     * has a study plan of 12 periods of 10 courses.
     *
     * @param list<string> $units
     * @param list<string> $levels
     * @param list<string> $courses
     */
    private function programmes(array $units, array $levels, array $courses): void
    {
        $unitIds = array_map($this->termId(...), $units);
        $levelIds = array_map($this->termId(...), $levels);
        $topics = ['Science', 'Engineering', 'Nursing', 'Business', 'Law', 'Arts', 'Education', 'Medicine', 'Design', 'Computing'];
        $today = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
        $rows = [];
        for ($i = 0; $i < self::PROGRAMMES; ++$i) {
            $topic = $topics[$i % count($topics)];
            $code = sprintf('PRG-%05d', $i);
            $modes = self::MODES[$i % count(self::MODES)];
            $languages = self::LANGUAGES[$i % count(self::LANGUAGES)];
            $deadline = $today->modify(($i % 200) - 100 . ' days');
            $plan = [];
            for ($p = 0; $p < 12; ++$p) {
                $plan[] = ['period' => 'Semester ' . ($p + 1), 'courses' => array_slice($courses, ($i * 7 + $p * 10) % (self::COURSES - 10) , 10)];
            }
            if ($i === 1234) {
                // The timed programme's plan holds courses 0 to 119, in order.
                $plan = [];
                for ($p = 0; $p < 12; ++$p) {
                    $plan[] = ['period' => 'Semester ' . ($p + 1), 'courses' => array_slice($courses, $p * 10, 10)];
                }
            }
            $index = [['code', 0, 'value_string', $code], ['deadline', 0, 'value_datetime', $deadline->format('Y-m-d H:i:s')]];
            foreach ($modes as $position => $mode) {
                $index[] = ['modes', $position, 'value_string', $mode];
            }
            foreach ($languages as $position => $language) {
                $index[] = ['languages', $position, 'value_string', $language];
            }
            $rows[] = [
                'uuid' => $this->uuid(),
                'slug' => 'programme-' . $i,
                'title' => $topic . ' programme ' . $i,
                'excerpt' => 'Study ' . strtolower($topic) . ', programme ' . $i . '.',
                'fields' => [
                    'code' => $code,
                    'award' => 'Bachelor of ' . $topic,
                    'duration' => 4,
                    'duration_unit' => 'years',
                    'credits' => 130,
                    'modes' => $modes,
                    'languages' => $languages,
                    'requirements' => [['requirement' => 'Secondary school certificate', 'note' => '']],
                    'outcomes' => [['outcome' => $topic . ' specialist']],
                    'tuition' => [['label' => 'Tuition', 'amount' => 20000, 'period' => 'year']],
                    'intakes' => ['09'],
                    'deadline' => $deadline->format('Y-m-d'),
                    'apply_url' => 'https://apply.example.edu/' . $i,
                    'study_plan' => $plan,
                ],
                'index' => $index,
                'terms' => [$unitIds[intdiv($i, 25) % count($unitIds)], $levelIds[$i % count($levelIds)]],
            ];
        }
        $this->insert('uni_programme', ['code' => 'PROBE-1'], $rows);
    }

    /**
     * Published items with revisions, index rows, terms and paths as the
     * content service stores them (the path prefix copied from a probe item).
     *
     * @param array<string, mixed> $probeFields
     * @param list<array{uuid: string, slug: string, title: string, excerpt: string, fields: array<string, mixed>, index: list<array{0: string, 1: int, 2: string, 3: string}>, terms: list<int>}> $all
     */
    private function insert(string $typeKey, array $probeFields, array $all): void
    {
        $probe = $this->content()->create($typeKey, 'en', ['title' => 'Probe', 'slug' => 'probe', 'fields' => $probeFields]);
        $this->service(WorkflowService::class)->apply($probe->uuid, 'publish');
        $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $probe->id)->where('is_canonical', true)->value('path');
        self::assertIsString($path);
        $prefix = substr($path, 0, -strlen('probe'));
        $type = $this->typeId($typeKey);
        $items = $this->db->quoteTable('content_items');
        $revisions = $this->db->quoteTable('content_revisions');
        $index = $this->db->quoteTable('content_field_index');
        $terms = $this->db->quoteTable('content_terms');
        $paths = $this->db->quoteTable('url_paths');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->transaction(function () use ($all, $prefix, $type, $items, $revisions, $index, $terms, $paths, $now): void {
            foreach (array_chunk($all, 500) as $rows) {
                $this->db->statement(
                    "INSERT INTO {$items} (`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `visibility`, `revision_count`, `published_at`, `created_at`, `updated_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 'en', ?, 0, ?, ?, 'published', 'public', 1, ?, ?, ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($r['uuid']), $type, IdGenerator::uuidToBytes($this->uuid()), $r['slug'], $r['title'], $now, $now, $now], $rows)),
                );
                $ids = [];
                foreach ($this->db->select("SELECT `id`, `slug` FROM {$items} WHERE `content_type_id` = ? AND `slug` IN (" . implode(', ', array_fill(0, count($rows), '?')) . ')', [$type, ...array_column($rows, 'slug')]) as $row) {
                    $ids[Row::string($row, 'slug')] = Row::int($row, 'id');
                }
                $this->db->statement(
                    "INSERT INTO {$revisions} (`uuid`, `content_item_id`, `number`, `title`, `excerpt`, `fields`, `blocks`, `created_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 1, ?, ?, ?, '[]', ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $ids[$r['slug']], $r['title'], $r['excerpt'], json_encode($r['fields'], JSON_THROW_ON_ERROR), $now], $rows)),
                );
                $this->db->statement("UPDATE {$items} i JOIN {$revisions} r ON r.`content_item_id` = i.`id` SET i.`current_revision_id` = r.`id`, i.`published_revision_id` = r.`id` WHERE i.`id` IN (" . implode(', ', $ids) . ')');
                foreach (['value_string', 'value_datetime'] as $column) {
                    $values = [];
                    $params = [];
                    foreach ($rows as $r) {
                        foreach ($r['index'] as [$key, $position, $kind, $value]) {
                            if ($kind === $column) {
                                $values[] = '(?, ?, ?, ?)';
                                array_push($params, $ids[$r['slug']], $key, $position, $value);
                            }
                        }
                    }
                    if ($values !== []) {
                        $this->db->statement("INSERT INTO {$index} (`content_item_id`, `field_key`, `position`, `{$column}`) VALUES " . implode(', ', $values), $params);
                    }
                }
                $values = [];
                $params = [];
                foreach ($rows as $r) {
                    foreach ($r['terms'] as $term) {
                        $values[] = '(?, ?, 0)';
                        array_push($params, $ids[$r['slug']], $term);
                    }
                }
                if ($values !== []) {
                    $this->db->statement("INSERT INTO {$terms} (`content_item_id`, `term_id`, `sort`) VALUES " . implode(', ', $values), $params);
                }
                $this->db->statement(
                    "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                    . " SELECT 'en', CONCAT(?, i.`slug`), SHA2(CONCAT(?, i.`slug`), 256), ?, i.`id`, 1, i.`created_at` FROM {$items} i WHERE i.`id` IN (" . implode(', ', $ids) . ')',
                    [$prefix, $prefix, UrlPathRepository::CONTENT],
                );
            }
        });
    }

    private function termId(string $uuid): int
    {
        return Row::scalarInt($this->db->table('terms')->where('uuid', IdGenerator::uuidToBytes($uuid))->value('id'));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function publish(string $type, array $input): string
    {
        $item = $this->content()->create($type, 'en', $input);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');

        return $item->uuid;
    }

    private function typeId(string $key): int
    {
        return Row::scalarInt($this->db->table('content_types')->where('key', $key)->value('id'));
    }

    private function best(callable $request, PageCache $cache): float
    {
        $best = INF;
        for ($run = 0; $run < 3; ++$run) {
            $cache->flush();
            $start = hrtime(true);
            $request();
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
