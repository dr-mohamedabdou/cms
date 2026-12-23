<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Directory;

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
 * Phase 20 exit criterion (ADR-039): with 300 departments in three levels
 * and 5,000 people, the directory's uncached pages stay within the 250 ms
 * budget: the people block (first page, a deep page, a letter, a name
 * search, a department with its sub-units), the full organization chart,
 * and a department's page. Departments are created through the content
 * service; people are inserted in SQL in the shape a probe person was
 * stored in. Each request is timed three times and the fastest counts.
 */
#[Group('performance')]
final class DirectoryPerformanceTest extends ExtensionTestCase
{
    private const float BUDGET_MS = 250.0;

    private const int PEOPLE = 5000;

    public function testTheDirectoryStaysWithinBudgetWithFiveThousandPeople(): void
    {
        $this->placePlugin(self::MODULES . '/directory');
        $this->plugins()->install('directory');
        $this->plugins()->activate('directory');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->actAs(null);

        $units = $this->units();
        self::assertCount(300, $units);
        $this->people($units);
        self::assertSame(self::PEOPLE + 1, $this->db->table('content_items')->where('content_type_id', $this->typeId('person'))->count());

        $this->publish('page', ['title' => 'Directory', 'slug' => 'staff', 'blocks' => [['type' => 'directory/people', 'attrs' => ['count' => 20]]]]);
        $this->publish('page', ['title' => 'Structure', 'slug' => 'structure', 'blocks' => [['type' => 'directory/org_chart', 'attrs' => ['depth' => 6, 'show_heads' => true]]]]);
        $top = $units[0];
        $cache = $this->service(PageCache::class);
        $visitor = $this->client();
        $requests = [
            'people, first page' => ['/staff', '>5,001 people<'],
            'people, page 200' => ['/staff?people_page=200', 'Page 200 of'],
            'people, letter M' => ['/staff?letter=M', 'people</p>'],
            'people, name search' => ['/staff?q=' . rawurlencode('Mira'), 'people</p>'],
            'people, department and sub-units' => ['/staff?unit=' . $top, 'people</p>'],
            'organization chart, 300 departments' => ['/structure', 'directory-chart-root'],
            'department page' => ['/units/unit-0', 'Head of department'],
        ];
        $timings = [];
        foreach ($requests as $name => [$path, $expect]) {
            $timings[$name] = $this->best(static function () use ($visitor, $path, $expect, $name): void {
                $response = $visitor->get($path);
                self::assertSame(200, $response->getStatusCode(), $name);
                self::assertStringContainsString($expect, (string) $response->getBody(), $name);
            }, $cache);
        }

        $chart = (string) $visitor->get('/structure')->getBody();
        self::assertSame(300, substr_count($chart, 'class="directory-chart-box"'), 'Every department is charted');
        self::assertSame(300, substr_count($chart, '<span class="visually-hidden">Head of department: </span>'), 'With its head');

        fwrite(STDERR, "\nDirectory with 300 departments and 5,000 people (best of 3, ms):\n");
        foreach ($timings as $name => $ms) {
            fwrite(STDERR, sprintf("  %7.1f  %s\n", $ms, $name));
        }
        foreach ($timings as $name => $ms) {
            self::assertLessThan(self::BUDGET_MS, $ms, $name);
        }
    }

    /**
     * Ten top-level departments, each with three sections of nine, nine and eight teams:
     * 300 in all, created and published through the content service.
     *
     * @return list<string> UUIDs, top-level ones first in each group
     */
    private function units(): array
    {
        $uuids = [];
        $n = 0;
        for ($a = 0; $a < 10; ++$a) {
            $top = $this->publish('unit', ['title' => 'Division ' . $a, 'slug' => 'unit-' . $n++, 'menu_order' => $a]);
            $uuids[] = $top;
            for ($b = 0; $b < 3; ++$b) {
                $section = $this->publish('unit', ['title' => 'Section ' . $a . '.' . $b, 'slug' => 'unit-' . $n++, 'parent' => $top]);
                $uuids[] = $section;
                for ($c = 0; $c < ($b === 2 ? 8 : 9); ++$c) {
                    $uuids[] = $this->publish('unit', ['title' => 'Team ' . $a . '.' . $b . '.' . $c, 'slug' => 'unit-' . $n++, 'parent' => $section]);
                }
            }
        }

        return $uuids;
    }

    /**
     * 5,000 published people spread over the departments, the first person
     * of each department its head, with revisions, index rows and paths as
     * the content service stores them (copied from a probe person).
     *
     * @param list<string> $units
     */
    private function people(array $units): void
    {
        $probe = $this->content()->create('person', 'en', ['title' => 'Probe Person', 'slug' => 'probe-person', 'fields' => ['sort_name' => 'Person, Probe', 'unit' => [$units[0]]]]);
        $this->service(WorkflowService::class)->apply($probe->uuid, 'publish');
        $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $probe->id)->where('is_canonical', true)->value('path');
        self::assertIsString($path);
        $prefix = substr($path, 0, -strlen('probe-person'));
        $type = $this->typeId('person');
        $given = ['Amal', 'Basma', 'Dina', 'Fadi', 'Ghada', 'Hadi', 'Iman', 'Jana', 'Karim', 'Lina', 'Mira', 'Nabil', 'Omar', 'Rana', 'Sami', 'Tala', 'Wael', 'Yara', 'Zein', 'Adam'];
        $family = ['Abbas', 'Badawi', 'Chami', 'Daher', 'Ezz', 'Farah', 'Ghanem', 'Haddad', 'Issa', 'Jaber', 'Khoury', 'Lahham', 'Mansour', 'Nassar', 'Odeh', 'Qasim', 'Rizk', 'Saad', 'Tawil', 'Younis', 'Zaki', 'Moussa', 'Mikhail', 'Matar', 'Wahbi'];
        $items = $this->db->quoteTable('content_items');
        $revisions = $this->db->quoteTable('content_revisions');
        $index = $this->db->quoteTable('content_field_index');
        $paths = $this->db->quoteTable('url_paths');
        $now = $this->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->db->transaction(function () use ($units, $prefix, $type, $given, $family, $items, $revisions, $index, $paths, $now): void {
            for ($chunk = 0; $chunk < self::PEOPLE / 500; ++$chunk) {
                $rows = [];
                for ($i = $chunk * 500; $i < ($chunk + 1) * 500; ++$i) {
                    $first = $given[$i % count($given)];
                    $last = $family[intdiv($i, count($given)) % count($family)];
                    $rows[] = ['slug' => 'person-' . $i, 'title' => $first . ' ' . $last . ' ' . $i, 'sort' => $last . ', ' . $first . ' ' . $i, 'unit' => $units[$i % count($units)], 'head' => $i < count($units)];
                }
                $this->db->statement(
                    "INSERT INTO {$items} (`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `visibility`, `revision_count`, `published_at`, `created_at`, `updated_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 'en', ?, 0, ?, ?, 'published', 'public', 1, ?, ?, ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $type, IdGenerator::uuidToBytes($this->uuid()), $r['slug'], $r['title'], $now, $now, $now], $rows)),
                );
                $ids = [];
                foreach ($this->db->select("SELECT `id`, `slug` FROM {$items} WHERE `content_type_id` = ? AND `slug` IN (" . implode(', ', array_fill(0, count($rows), '?')) . ')', [$type, ...array_column($rows, 'slug')]) as $row) {
                    $ids[Row::string($row, 'slug')] = Row::int($row, 'id');
                }
                $this->db->statement(
                    "INSERT INTO {$revisions} (`uuid`, `content_item_id`, `number`, `title`, `excerpt`, `fields`, `blocks`, `created_at`) VALUES "
                    . implode(', ', array_fill(0, count($rows), "(?, ?, 1, ?, '', ?, '[]', ?)")),
                    array_merge(...array_map(fn(array $r): array => [IdGenerator::uuidToBytes($this->uuid()), $ids[$r['slug']], $r['title'], json_encode(['sort_name' => $r['sort'], 'position' => 'Officer', 'unit' => [$r['unit']], 'head' => $r['head']], JSON_THROW_ON_ERROR), $now], $rows)),
                );
                $this->db->statement("UPDATE {$items} i JOIN {$revisions} r ON r.`content_item_id` = i.`id` SET i.`current_revision_id` = r.`id`, i.`published_revision_id` = r.`id` WHERE i.`id` IN (" . implode(', ', $ids) . ')');
                $this->db->statement(
                    "INSERT INTO {$index} (`content_item_id`, `field_key`, `position`, `value_string`, `value_ref_uuid`, `value_number`) VALUES "
                    . implode(', ', array_fill(0, 3 * count($rows), '(?, ?, 0, ?, ?, ?)')),
                    array_merge(...array_map(static fn(array $r): array => [
                        $ids[$r['slug']], 'sort_name', $r['sort'], null, null,
                        $ids[$r['slug']], 'unit', null, IdGenerator::uuidToBytes($r['unit']), null,
                        $ids[$r['slug']], 'head', null, null, $r['head'] ? 1 : 0,
                    ], $rows)),
                );
                $this->db->statement(
                    "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                    . " SELECT 'en', CONCAT(?, i.`slug`), SHA2(CONCAT(?, i.`slug`), 256), ?, i.`id`, 1, i.`created_at` FROM {$items} i WHERE i.`id` IN (" . implode(', ', $ids) . ')',
                    [$prefix, $prefix, UrlPathRepository::CONTENT],
                );
            }
        });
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
