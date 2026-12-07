<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Field\FieldNormalizer;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Keeps content_field_index and content_relations in step with an item's
 * live revision: the published one, or the working one before the first
 * publication. Relations come from top-level relation fields
 * (`relation_key` = the field key) and reusable block references
 * (`block:reusable_block`).
 *
 * @internal
 */
final readonly class ContentIndexer
{
    public const string REUSABLE_RELATION = 'block:reusable_block';

    public function __construct(
        private Connection $db,
        private RevisionRepository $revisions,
        private FieldGroupRepository $fieldGroups,
        private FieldNormalizer $fields,
        private EventDispatcherInterface $events,
    ) {}

    public function index(ContentItem $item): void
    {
        $this->rebuild($item);
        $this->events->dispatch(new ContentIndexed($item));
    }

    private function rebuild(ContentItem $item): void
    {
        $this->db->table('content_field_index')->where('content_item_id', $item->id)->delete();
        $this->db->table('content_relations')->where('from_item_id', $item->id)->delete();
        $revisionId = $item->publishedRevisionId ?? $item->currentRevisionId;
        $revision = $revisionId === null ? null : $this->revisions->find($revisionId);
        if ($revision === null) {
            return;
        }
        $definitions = $this->fieldGroups->fieldsFor($item->typeKey);

        foreach ($this->fields->indexValues($definitions, $revision->fields) as $key => $values) {
            foreach ($values as $position => $value) {
                $this->db->table('content_field_index')->insert([
                    'content_item_id' => $item->id,
                    'field_key' => $key,
                    'position' => $position,
                    'value_string' => $value->string,
                    'value_number' => $value->number,
                    'value_datetime' => $value->datetime,
                    'value_ref_uuid' => $value->reference === null ? null : self::bytes($value->reference),
                ]);
            }
        }

        $relations = [];
        foreach ($definitions as $definition) {
            if ($definition->type === 'relation' && is_array($revision->fields[$definition->key] ?? null)) {
                foreach ($revision->fields[$definition->key] as $uuid) {
                    if (is_string($uuid)) {
                        $relations[] = [$definition->key, $uuid];
                    }
                }
            }
        }
        foreach (self::reusableRefs($revision->blocks) as $uuid) {
            $relations[] = [self::REUSABLE_RELATION, $uuid];
        }
        foreach ($relations as $sort => [$key, $uuid]) {
            $bytes = self::bytes($uuid);
            if ($bytes !== null) {
                $this->db->table('content_relations')->insert(['from_item_id' => $item->id, 'to_item_uuid' => $bytes, 'relation_key' => $key, 'sort' => min($sort, 32767)]);
            }
        }
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<string>
     */
    public static function reusableRefs(array $blocks): array
    {
        $refs = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'reusable_block' && is_array($block['attrs'] ?? null) && is_array($block['attrs']['ref'] ?? null)) {
                foreach ($block['attrs']['ref'] as $uuid) {
                    if (is_string($uuid)) {
                        $refs[] = $uuid;
                    }
                }
            }
            if (is_array($block['children'] ?? null)) {
                array_push($refs, ...self::reusableRefs($block['children']));
            }
        }

        return array_values(array_unique($refs));
    }

    private static function bytes(string $uuid): ?string
    {
        try {
            return IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
