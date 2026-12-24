<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Performance;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Frontend\PageCache;
use Cms\Routing\UrlPathRepository;
use Cms\Search\DocumentBuilder;
use Cms\Search\Text\SearchText;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * The 50,000-item site of the performance tests (TESTING_STRATEGY.md §2),
 * seeded directly in SQL, and a timer. Used by tests extending
 * ContentTestCase.
 */
trait FiftyThousandItems
{
    protected const int ITEMS = 50_000;
    /** Words of generated text per item in the search index, besides its title. */
    protected const int BODY_WORDS = 40;

    /**
     * The fastest of three runs, in milliseconds. A flush runs before the
     * timer starts.
     */
    protected function best(callable $request, ?PageCache $flush = null): float
    {
        $best = INF;
        for ($run = 0; $run < 3; ++$run) {
            $flush?->flush();
            $start = hrtime(true);
            $request();
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    }

    /**
     * The stored path prefix of each type, taken from a post and a page
     * created through the content service (so the seed uses the real rules).
     *
     * @return array{post: string, page: string}
     */
    protected function pathPrefixes(): array
    {
        $prefixes = [];
        foreach (['post', 'page'] as $type) {
            $item = $this->content()->create($type, 'en', ['title' => 'Probe ' . $type, 'slug' => 'probe-' . $type]);
            $path = $this->db->table('url_paths')->where('subject_type', UrlPathRepository::CONTENT)->where('subject_id', $item->id)->where('is_canonical', true)->value('path');
            self::assertIsString($path);
            self::assertStringEndsWith('probe-' . $type, $path);
            $prefixes[$type] = substr($path, 0, -strlen('probe-' . $type));
        }

        return ['post' => $prefixes['post'], 'page' => $prefixes['page']];
    }

    /**
     * Inserts the items and their paths directly, a thousand rows a
     * statement: 45,000 posts and 5,000 pages, half English and half Arabic,
     * six in seven published. Returns the first item's id.
     *
     * @param array{post: string, page: string} $prefixes
     */
    protected function seed(int $ownerId, array $prefixes): int
    {
        $types = [];
        foreach ($this->db->table('content_types')->select('id', 'key')->get() as $row) {
            $types[Row::string($row, 'key')] = Row::int($row, 'id');
        }
        $statuses = ['published', 'published', 'published', 'published', 'published', 'published', 'draft'];
        $items = $this->db->quoteTable('content_items');
        $paths = $this->db->quoteTable('url_paths');
        $columns = '(`uuid`, `content_type_id`, `language_code`, `translation_group_uuid`, `parent_scope`, `slug`, `title`, `status`, `visibility`, `owner_id`, `author_id`, `revision_count`, `published_at`, `created_at`, `updated_at`)';
        $base = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
        $firstId = null;
        $this->db->transaction(function () use ($types, $statuses, $items, $paths, $columns, $base, $ownerId, $prefixes, &$firstId): void {
            for ($chunk = 0; $chunk < self::ITEMS / 1000; ++$chunk) {
                $placeholders = [];
                $bindings = [];
                for ($i = $chunk * 1000; $i < ($chunk + 1) * 1000; ++$i) {
                    $language = $i % 2 === 0 ? 'en' : 'ar';
                    $status = $statuses[$i % count($statuses)];
                    $date = $base->modify('+' . $i . ' minutes');
                    $placeholders[] = "(?, ?, ?, ?, 0, ?, ?, ?, 'public', ?, ?, 1, ?, ?, ?)";
                    array_push(
                        $bindings,
                        IdGenerator::uuidToBytes($this->uuid()),
                        $i < 5000 ? $types['page'] : $types['post'],
                        $language,
                        IdGenerator::uuidToBytes($this->uuid()),
                        'item-' . $i,
                        ($language === 'ar' ? 'عنصر ' : 'Item ') . $i,
                        $status,
                        $ownerId,
                        $ownerId,
                        $status === 'published' ? $date : null,
                        $date,
                        $date,
                    );
                }
                $this->db->statement("INSERT INTO {$items} {$columns} VALUES " . implode(', ', $placeholders), $bindings);
                $firstId ??= Row::scalarInt($this->db->scalar("SELECT MIN(`id`) FROM {$items} WHERE `slug` = 'item-0'"));
            }
            // Canonical paths, computed as UrlPathRepository stores them (SHA-256 of the path).
            $this->db->statement(
                "INSERT INTO {$paths} (`language_code`, `path`, `path_hash`, `subject_type`, `subject_id`, `is_canonical`, `created_at`)"
                . ' SELECT i.`language_code`, CONCAT(IF(i.`content_type_id` = ?, ?, ?), i.`slug`), SHA2(CONCAT(IF(i.`content_type_id` = ?, ?, ?), i.`slug`), 256), ?, i.`id`, 1, i.`created_at`'
                . " FROM {$items} i WHERE i.`id` >= ?",
                [$types['page'], $prefixes['page'], $prefixes['post'], $types['page'], $prefixes['page'], $prefixes['post'], UrlPathRepository::CONTENT, $firstId],
            );
        });
        self::assertIsInt($firstId);
        $this->refreshStatistics('content_items', 'url_paths');

        return $firstId;
    }

    /**
     * Brings the tables' index statistics up to date, as InnoDB does by
     * itself in the background once a tenth of a table has changed. Measured
     * straight after a bulk insert, the optimizer may still hold the
     * statistics of an almost empty table and choose plans a live site
     * would not.
     */
    protected function refreshStatistics(string ...$tables): void
    {
        foreach ($tables as $table) {
            $this->db->select('ANALYZE TABLE ' . $this->db->quoteTable($table));
        }
    }

    /**
     * Fills the search index (ADR-034) as DatabaseBackend stores it: each
     * item gets its title and about forty words of generated text drawn
     * mostly from the commoner words of a 2,000-word vocabulary, so common
     * words match thousands of items, as on a real site.
     */
    protected function index(int $firstId): void
    {
        $documents = $this->db->quoteTable('search_documents');
        $terms = $this->db->quoteTable('search_terms');
        $items = $this->db->quoteTable('content_items');
        $types = [];
        foreach ($this->db->table('content_types')->select('id', 'key')->get() as $row) {
            $types[Row::int($row, 'id')] = Row::string($row, 'key');
        }
        $random = new Randomizer(new Xoshiro256StarStar(hash('sha256', 'search-seed', true)));
        $termRows = [];
        foreach (array_chunk($this->db->select("SELECT `id`, `content_type_id`, `language_code`, `title`, `created_at` FROM {$items} WHERE `id` >= ? ORDER BY `id`", [$firstId]), 500) as $chunk) {
            $placeholders = [];
            $bindings = [];
            foreach ($chunk as $row) {
                $id = Row::int($row, 'id');
                $language = Row::string($row, 'language_code');
                $vocabulary = self::words($language);
                $words = [];
                for ($w = 0; $w < self::BODY_WORDS; ++$w) {
                    $words[] = $vocabulary[(int) floor(count($vocabulary) * $random->getFloat(0, 1) ** 2)];
                }
                $body = implode(' ', $words) . '.';
                $title = Row::string($row, 'title');
                $weights = [];
                foreach ([[$title, DocumentBuilder::TITLE_WEIGHT], [$body, DocumentBuilder::BODY_WEIGHT]] as [$text, $weight]) {
                    foreach (SearchText::terms($text) as $term) {
                        $weights[$term] = ($weights[$term] ?? 0) + $weight;
                    }
                }
                foreach ($weights as $term => $weight) {
                    array_push($termRows, (string) $term, $id, $weight);
                }
                if (count($termRows) >= 3000) {
                    $this->insertTerms($terms, $termRows);
                    $termRows = [];
                }
                $placeholders[] = "(?, ?, ?, ?, '', ?, ?, ?)";
                array_push($bindings, $id, $language, $types[Row::int($row, 'content_type_id')] ?? 'post', $title, $body, Row::string($row, 'created_at'), Row::string($row, 'created_at'));
            }
            $this->db->statement("INSERT INTO {$documents} (`content_item_id`, `language_code`, `type_key`, `title`, `excerpt`, `body`, `item_date`, `indexed_at`) VALUES " . implode(', ', $placeholders), $bindings);
        }
        $this->insertTerms($terms, $termRows);
    }

    /**
     * @param list<int|string> $rows term, item id and weight, repeated
     */
    private function insertTerms(string $table, array $rows): void
    {
        if ($rows !== []) {
            $this->db->statement("INSERT INTO {$table} (`term`, `content_item_id`, `weight`) VALUES " . implode(', ', array_fill(0, intdiv(count($rows), 3), '(?, ?, ?)')), $rows);
        }
    }

    /**
     * A fixed vocabulary of 2,000 made-up words per language; Arabic ones
     * sometimes carry the article, so stems are indexed too.
     *
     * @return list<string>
     */
    protected static function words(string $language): array
    {
        $syllables = $language === 'ar'
                ? ['با', 'تو', 'سي', 'مر', 'لا', 'نو', 'كا', 'دي', 'رة', 'شم', 'عل', 'حب', 'فق', 'جو', 'صل', 'زي', 'طا', 'قم', 'وس', 'هي']
                : ['ba', 'lo', 'mi', 'ter', 'san', 'ko', 'ri', 'pel', 'dun', 'va', 'sto', 'ne', 'gar', 'fi', 'qu', 'hal', 'mon', 'ze', 'tra', 'wil'];
        $words = [];
        foreach ($syllables as $a) {
            foreach ($syllables as $b) {
                foreach (array_slice($syllables, 0, 5) as $c) {
                    $words[] = $a . $b . $c;
                }
            }
        }
        if ($language === 'ar') {
            foreach ($words as $n => $word) {
                $words[$n] = $n % 3 === 0 ? 'ال' . $word : $word;
            }
        }

        return $words;
    }

    protected function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
