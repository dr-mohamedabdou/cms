<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\Database\PluginDatabase;
use Cms\Extension\Api\PluginContext;

/**
 * The audit's tables (ADR-041). Findings carry a copy of their page's type,
 * language, title and path, so the report reads one table. Duplicate
 * titles and descriptions are worked out from the pages table whenever a
 * page's hashes change.
 *
 * @phpstan-import-type Finding from Checks
 * @phpstan-import-type Link from Checks
 * @phpstan-type Page array{item: string, type: string, language: string, title: string, path: string, title_hash: string, description_hash: ?string}
 */
final readonly class Store
{
    /** Pages compared at most when one title or description is shared. */
    public const int MAX_DUPLICATES = 500;

    private const array DUPLICATES = ['title_hash' => 'duplicate_title', 'description_hash' => 'duplicate_description'];

    private PluginDatabase $db;

    public function __construct(private PluginContext $context)
    {
        $this->db = $context->database();
    }

    /**
     * @return Page|null
     */
    public function page(string $item): ?array
    {
        $row = $this->db->table('pages')->where('item', $item)->first();

        return $row === null ? null : self::toPage($row);
    }

    /**
     * Stores a page's findings and links in place of the earlier ones, then
     * brings the duplicate findings of its old and new hashes up to date.
     *
     * @param Page $page
     * @param list<Finding> $findings
     * @param list<Link> $links
     */
    public function save(array $page, array $findings, array $links): void
    {
        $old = $this->page($page['item']);
        $this->db->transaction(function () use ($page, $findings, $links, $old): void {
            $values = $page + ['checked_at' => $this->context->clock()->now()];
            if ($old === null) {
                $this->db->table('pages')->insert($values);
            } else {
                $this->db->table('pages')->where('item', $page['item'])->update($values);
            }
            $this->db->table('findings')->where('item', $page['item'])->whereIn('kind', array_values(array_diff(array_keys(Checks::KINDS), self::DUPLICATES)))->delete();
            if ($old !== null && ($old['title'] !== $page['title'] || $old['path'] !== $page['path'] || $old['type'] !== $page['type'])) {
                $this->db->table('findings')->where('item', $page['item'])->update(['title' => $page['title'], 'path' => $page['path'], 'type' => $page['type']]);
            }
            foreach ($findings as $finding) {
                $this->db->table('findings')->insert(self::findingRow($page, $finding));
            }
            $this->db->table('links')->where('item', $page['item'])->delete();
            foreach ($links as $link) {
                $this->db->table('links')->insert(['item' => $page['item'], 'target_item' => $link['target_item'], 'path_hash' => $link['path_hash']]);
            }
            foreach (self::DUPLICATES as $column => $kind) {
                foreach (array_unique(array_filter([$old[$column] ?? null, $page[$column]])) as $hash) {
                    $this->duplicates($page['language'], $column, $hash);
                }
                if ($old !== null && $old['language'] !== $page['language'] && $old[$column] !== null) {
                    $this->duplicates($old['language'], $column, $old[$column]);
                }
            }
        });
    }

    /** Removes a page that is no longer live, with its findings and links. */
    public function forget(string $item): void
    {
        $old = $this->page($item);
        if ($old === null) {
            return;
        }
        $this->db->transaction(function () use ($item, $old): void {
            $this->db->table('pages')->where('item', $item)->delete();
            $this->db->table('findings')->where('item', $item)->delete();
            $this->db->table('links')->where('item', $item)->delete();
            foreach (array_keys(self::DUPLICATES) as $column) {
                if ($old[$column] !== null) {
                    $this->duplicates($old['language'], $column, $old[$column]);
                }
            }
        });
    }

    /**
     * Pages that link to an item or a path (by its hash), at most $limit.
     *
     * @return list<string>
     */
    public function linkers(?string $item, ?string $pathHash, int $limit): array
    {
        $found = [];
        foreach (array_filter(['target_item' => $item, 'path_hash' => $pathHash]) as $column => $value) {
            foreach ($this->db->table('links')->select('item')->where($column, $value)->orderBy('id')->limit($limit)->get() as $row) {
                $found[self::text($row, 'item')] = true;
            }
        }

        return array_slice(array_keys($found), 0, $limit);
    }

    /**
     * Pages not checked since $since (left behind by a full pass).
     *
     * @return list<string>
     */
    public function staleSince(\DateTimeImmutable $since, int $limit): array
    {
        $rows = $this->db->table('pages')->select('item')->where('checked_at', '<', $since)->limit($limit)->get();

        return array_values(array_map(static fn(array $row): string => self::text($row, 'item'), $rows));
    }

    public function state(string $name): ?string
    {
        $row = $this->db->table('state')->where('name', $name)->first();

        return $row === null ? null : self::text($row, 'value');
    }

    public function setState(string $name, ?string $value): void
    {
        $this->db->table('state')->where('name', $name)->delete();
        if ($value !== null) {
            $this->db->table('state')->insert(['name' => $name, 'value' => $value]);
        }
    }

    /**
     * Marks every page sharing a hash as a duplicate, or none when only one
     * page has it.
     */
    private function duplicates(string $language, string $column, string $hash): void
    {
        $kind = self::DUPLICATES[$column];
        $rows = $this->db->table('pages')->where('language', $language)->where($column, $hash)->orderBy('id')->limit(self::MAX_DUPLICATES)->get();
        $pages = array_map(self::toPage(...), $rows);
        $items = array_column($pages, 'item');
        if ($items !== []) {
            $this->db->table('findings')->whereIn('item', $items)->where('kind', $kind)->delete();
        }
        if (count($pages) < 2) {
            return;
        }
        foreach ($pages as $page) {
            $this->db->table('findings')->insert(self::findingRow($page, Checks::finding($kind, (string) (count($pages) - 1))));
        }
    }

    /**
     * @param Page $page
     * @param Finding $finding
     *
     * @return array<string, string>
     */
    private static function findingRow(array $page, array $finding): array
    {
        return [
            'item' => $page['item'], 'type' => $page['type'], 'language' => $page['language'], 'title' => $page['title'], 'path' => $page['path'],
            'kind' => $finding['kind'], 'severity' => $finding['severity'], 'detail' => $finding['detail'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function text(array $row, string $key): string
    {
        return is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Page
     */
    private static function toPage(array $row): array
    {
        $text = static fn(string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';

        return [
            'item' => $text('item'), 'type' => $text('type'), 'language' => $text('language'), 'title' => $text('title'), 'path' => $text('path'),
            'title_hash' => $text('title_hash'), 'description_hash' => is_string($row['description_hash'] ?? null) ? $row['description_hash'] : null,
        ];
    }
}
