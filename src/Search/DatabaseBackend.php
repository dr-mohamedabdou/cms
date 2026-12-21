<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Contracts\Search\SearchDocument;
use Cms\Contracts\Search\SearchQuery;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * The built-in search index (ADR-034): a word index in the site's own
 * database (search_documents, search_terms). It works the same on MySQL
 * and MariaDB, keeps two-letter words and needs no server settings. The
 * core always keeps it current, whichever backend visitors are served by.
 *
 * @internal
 */
final readonly class DatabaseBackend implements SearchBackendInterface
{
    public const string KEY = 'database';

    /** Rows per INSERT statement. */
    private const int CHUNK = 400;

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): array
    {
        return ['en' => 'Built-in database index', 'ar' => 'الفهرس المدمج في قاعدة البيانات'];
    }

    public function index(SearchDocument $document): void
    {
        $id = $this->itemId($document->uuid);
        if ($id !== null) {
            $this->store($id, $document);
        }
    }

    /**
     * Replaces the item's document and terms. Runs inside the caller's
     * transaction when there is one.
     */
    public function store(int $itemId, SearchDocument $document): void
    {
        $this->forget($itemId);
        $this->db->table('search_documents')->insert([
            'content_item_id' => $itemId,
            'language_code' => $document->language,
            'type_key' => $document->type,
            'title' => $document->title,
            'excerpt' => $document->excerpt,
            'body' => $document->body,
            'item_date' => self::stamp($document->date),
            'indexed_at' => self::stamp($this->clock->now()),
        ]);
        $table = $this->db->quoteTable('search_terms');
        foreach (array_chunk($document->terms, self::CHUNK, true) as $chunk) {
            $bindings = [];
            foreach ($chunk as $term => $weight) {
                // PHP turns a numeric key such as "2026" into an integer.
                array_push($bindings, (string) $term, $itemId, min(65535, $weight));
            }
            $this->db->statement(
                "INSERT INTO {$table} (`term`, `content_item_id`, `weight`) VALUES " . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')),
                $bindings,
            );
        }
    }

    public function remove(string $uuid): void
    {
        $id = $this->itemId($uuid);
        if ($id !== null) {
            $this->forget($id);
        }
    }

    public function forget(int $itemId): void
    {
        $this->db->table('search_terms')->where('content_item_id', $itemId)->delete();
        $this->db->table('search_documents')->where('content_item_id', $itemId)->delete();
    }

    public function clear(): void
    {
        $this->db->table('search_terms')->delete(true);
        $this->db->table('search_documents')->delete(true);
    }

    public function search(SearchQuery $query): array
    {
        if ($query->words === []) {
            return [];
        }
        $last = array_key_last($query->words);
        $conditions = [];
        $bindings = [];
        foreach ($query->words as $i => $variants) {
            $parts = ['t.`term` IN (' . implode(', ', array_fill(0, count($variants), '?')) . ')'];
            $values = $variants;
            if ($i === $last && $query->prefix) {
                foreach ($variants as $variant) {
                    $parts[] = "t.`term` LIKE ? ESCAPE '!'";
                    $values[] = addcslashes($variant, '%_!') . '%';
                }
            }
            $conditions[] = ['(' . implode(' OR ', $parts) . ')', $values];
        }
        // Each word must match at least one term: count the words matched.
        $matched = [];
        $where = [];
        foreach ($conditions as [$sql, $values]) {
            $matched[] = "MAX(CASE WHEN {$sql} THEN 1 ELSE 0 END)";
            array_push($bindings, ...$values);
        }
        $whereBindings = [];
        foreach ($conditions as [$sql, $values]) {
            $where[] = $sql;
            array_push($whereBindings, ...$values);
        }
        $filters = ['d.`language_code` = ?'];
        $filterBindings = [$query->language];
        if ($query->types !== []) {
            $filters[] = 'd.`type_key` IN (' . implode(', ', array_fill(0, count($query->types), '?')) . ')';
            array_push($filterBindings, ...$query->types);
        }
        $terms = $this->db->quoteTable('search_terms');
        $documents = $this->db->quoteTable('search_documents');
        $items = $this->db->quoteTable('content_items');
        $limit = max(1, min(1000, $query->limit));
        $sql = 'SELECT i.`uuid`, SUM(t.`weight`) AS score, MAX(d.`item_date`) AS item_date, ' . implode(' + ', $matched) . ' AS matched'
            . " FROM {$terms} t JOIN {$documents} d ON d.`content_item_id` = t.`content_item_id` JOIN {$items} i ON i.`id` = t.`content_item_id`"
            . ' WHERE (' . implode(' OR ', $where) . ') AND ' . implode(' AND ', $filters)
            . ' GROUP BY i.`uuid` HAVING matched = ' . count($conditions)
            . ' ORDER BY score DESC, item_date DESC, i.`uuid` LIMIT ' . $limit;
        $rows = $this->db->select($sql, [...$bindings, ...$whereBindings, ...$filterBindings]);

        return array_map(static fn(array $row): string => IdGenerator::bytesToUuid(Row::string($row, 'uuid')), $rows);
    }

    /** Documents in the index. */
    public function count(): int
    {
        return $this->db->table('search_documents')->count();
    }

    private function itemId(string $uuid): ?int
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $id = $this->db->table('content_items')->where('uuid', $bytes)->value('id');

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    private static function stamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
