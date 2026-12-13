<?php

declare(strict_types=1);

namespace Cms\Content\Taxonomy;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Storage for taxonomies, terms and content_terms.
 *
 * @internal
 */
final class TaxonomyRepository
{
    /** @var array<string, Taxonomy>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array<string, Taxonomy> key => taxonomy
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->table('taxonomies')->orderBy('is_system', 'desc')->orderBy('id')->get() as $row) {
                $taxonomy = Taxonomy::fromRow($row);
                $this->cache[$taxonomy->key] = $taxonomy;
            }
        }

        return $this->cache;
    }

    public function find(string $key): ?Taxonomy
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return list<Taxonomy>
     */
    public function forType(string $contentType): array
    {
        return array_values(array_filter($this->all(), static fn(Taxonomy $t): bool => $t->appliesTo($contentType)));
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertTaxonomy(array $values): int
    {
        $this->cache = null;

        return $this->db->table('taxonomies')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateTaxonomy(int $id, array $values): void
    {
        $this->db->table('taxonomies')->where('id', $id)->update($values);
        $this->cache = null;
    }

    public function deleteTaxonomy(int $id): void
    {
        $this->db->table('taxonomies')->where('id', $id)->delete();
        $this->cache = null;
    }

    public function findTerm(string $uuid): ?Term
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $row = $this->db->selectOne($this->selectTerms() . ' WHERE t.`uuid` = ?', [$bytes]);

        return $row === null ? null : Term::fromRow($row);
    }

    public function findTermBySlug(int $taxonomyId, string $language, string $slug): ?Term
    {
        $row = $this->db->selectOne($this->selectTerms() . ' WHERE t.`taxonomy_id` = ? AND t.`language_code` = ? AND t.`slug` = ?', [$taxonomyId, $language, $slug]);

        return $row === null ? null : Term::fromRow($row);
    }

    /**
     * Terms of a taxonomy in a language, parents before children, with item counts.
     *
     * @return list<Term>
     */
    public function terms(int $taxonomyId, string $language): array
    {
        $counts = $this->db->quoteTable('content_terms');
        $rows = $this->db->select(
            $this->selectTerms(", (SELECT COUNT(*) FROM {$counts} ct WHERE ct.`term_id` = t.`id`) AS item_count")
            . ' WHERE t.`taxonomy_id` = ? AND t.`language_code` = ? ORDER BY t.`sort`, t.`name`',
            [$taxonomyId, $language],
        );

        return self::tree(array_map(Term::fromRow(...), $rows));
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<Term>
     */
    public function termsByUuid(array $uuids): array
    {
        $bytes = [];
        foreach ($uuids as $uuid) {
            try {
                $bytes[] = IdGenerator::uuidToBytes($uuid);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }
        if ($bytes === []) {
            return [];
        }

        return array_map(Term::fromRow(...), $this->db->select(
            $this->selectTerms() . ' WHERE t.`uuid` IN (' . implode(', ', array_fill(0, count($bytes), '?')) . ')',
            $bytes,
        ));
    }

    /**
     * @return array<string, Term> language => term
     */
    public function termTranslations(string $group): array
    {
        $terms = [];
        foreach ($this->db->select($this->selectTerms() . ' WHERE t.`translation_group_uuid` = ?', [IdGenerator::uuidToBytes($group)]) as $row) {
            $term = Term::fromRow($row);
            $terms[$term->language] = $term;
        }

        return $terms;
    }

    public function termSlugTaken(int $taxonomyId, string $language, string $slug, ?int $exceptId): bool
    {
        $query = $this->db->table('terms')->where('taxonomy_id', $taxonomyId)->where('language_code', $language)->where('slug', $slug);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }

        return $query->exists();
    }

    public function isSelfOrDescendant(int $candidate, int $id): bool
    {
        $current = $candidate;
        for ($guard = 0; $guard < 100; $guard++) {
            if ($current === $id) {
                return true;
            }
            $parent = $this->db->table('terms')->where('id', $current)->value('parent_id');
            if ($parent === null) {
                return false;
            }
            $current = Row::scalarInt($parent);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertTerm(array $values): int
    {
        return $this->db->table('terms')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateTerm(int $id, array $values): void
    {
        $this->db->table('terms')->where('id', $id)->update($values);
    }

    /**
     * Deletes a term; its children move up to its parent.
     */
    public function deleteTerm(Term $term): void
    {
        $this->db->table('terms')->where('parent_id', $term->id)->update(['parent_id' => $term->parentId]);
        $this->db->table('terms')->where('id', $term->id)->delete();
    }

    /**
     * Term ids of an item, by taxonomy id.
     *
     * @return array<int, list<int>>
     */
    public function termIdsFor(int $itemId): array
    {
        $terms = $this->db->quoteTable('terms');
        $ids = [];
        foreach ($this->db->select("SELECT t.`taxonomy_id`, t.`id` FROM {$this->db->quoteTable('content_terms')} ct JOIN {$terms} t ON t.`id` = ct.`term_id` WHERE ct.`content_item_id` = ? ORDER BY ct.`sort`", [$itemId]) as $row) {
            $ids[Row::int($row, 'taxonomy_id')][] = Row::int($row, 'id');
        }

        return $ids;
    }

    /**
     * Term UUIDs of an item, by taxonomy key.
     *
     * @return array<string, list<string>>
     */
    public function termUuidsFor(int $itemId): array
    {
        return $this->termUuidsForMany([$itemId])[$itemId];
    }

    /**
     * termUuidsFor() for several items in one query.
     *
     * @param list<int> $itemIds
     *
     * @return array<int, array<string, list<string>>> item id => taxonomy key => term UUIDs
     */
    public function termUuidsForMany(array $itemIds): array
    {
        $itemIds = array_values(array_unique($itemIds));
        $result = array_fill_keys($itemIds, []);
        if ($itemIds === []) {
            return $result;
        }
        $byId = [];
        foreach ($this->all() as $taxonomy) {
            $byId[$taxonomy->id] = $taxonomy->key;
        }
        $terms = $this->db->quoteTable('terms');
        $in = implode(', ', array_fill(0, count($itemIds), '?'));
        foreach ($this->db->select("SELECT ct.`content_item_id`, t.`taxonomy_id`, t.`uuid` FROM {$this->db->quoteTable('content_terms')} ct JOIN {$terms} t ON t.`id` = ct.`term_id` WHERE ct.`content_item_id` IN ({$in}) ORDER BY ct.`content_item_id`, ct.`sort`", $itemIds) as $row) {
            $key = $byId[Row::int($row, 'taxonomy_id')] ?? null;
            if ($key !== null) {
                $result[Row::int($row, 'content_item_id')][$key][] = IdGenerator::bytesToUuid(Row::string($row, 'uuid'));
            }
        }

        return $result;
    }

    /**
     * Replaces an item's terms.
     *
     * @param list<int> $termIds in order
     */
    public function setTerms(int $itemId, array $termIds): void
    {
        $this->db->table('content_terms')->where('content_item_id', $itemId)->delete();
        foreach (array_values(array_unique($termIds)) as $sort => $termId) {
            $this->db->table('content_terms')->insert(['content_item_id' => $itemId, 'term_id' => $termId, 'sort' => $sort]);
        }
    }

    private function selectTerms(string $extra = ''): string
    {
        return 'SELECT t.*, p.`uuid` AS parent_uuid' . $extra . ' FROM ' . $this->db->quoteTable('terms') . ' t LEFT JOIN ' . $this->db->quoteTable('terms') . ' p ON p.`id` = t.`parent_id`';
    }

    /**
     * Orders terms depth first: each parent followed by its children.
     *
     * @param list<Term> $terms
     *
     * @return list<Term>
     */
    private static function tree(array $terms): array
    {
        $children = [];
        $ids = [];
        foreach ($terms as $term) {
            $ids[$term->id] = true;
        }
        foreach ($terms as $term) {
            $parent = $term->parentId !== null && isset($ids[$term->parentId]) ? $term->parentId : 0;
            $children[$parent][] = $term;
        }
        $ordered = [];
        $walk = static function (int $parent, int $depth) use (&$walk, &$ordered, $children): void {
            foreach ($children[$parent] ?? [] as $term) {
                $ordered[] = $term->withDepth($depth);
                if ($depth < 20) {
                    $walk($term->id, $depth + 1);
                }
            }
        };
        $walk(0, 0);

        return $ordered;
    }
}
