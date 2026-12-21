<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\LiveCondition;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Search\SearchQuery;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Theme\PublicContent;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Search for visitors and the content API (ADR-034). The chosen backend
 * ranks; the core then keeps only live, public items of routable types in
 * the language, pages them and builds snippets. When the chosen backend
 * fails, the database index answers; until the index has been built once,
 * the old title-and-excerpt match does.
 *
 * @internal
 */
final readonly class SearchService
{
    public const int MAX_RESULTS = 1000;

    public function __construct(
        private BackendRegistry $backends,
        private SearchState $state,
        private Connection $db,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private PublicContent $public,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<string> $types content type keys; [] for every routable type
     */
    public function search(string $text, string $language, array $types, int $limit, int $offset): SearchResults
    {
        $query = QueryParser::parse($text, $language, $types, self::MAX_RESULTS);
        if ($query === null) {
            return SearchResults::none();
        }
        $limit = max(1, min(PublicContent::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $state = $this->state->get();
        if (!$state['ever_ready']) {
            $list = $this->public->list($language, $types, null, $query->text, $limit, $offset);
            // No live title is at hand without the index: templates print the item's own.
            $hits = array_map(static fn($item): array => ['item' => $item, 'title' => [], 'snippet' => []], $list['items']);

            return new SearchResults($hits, $list['total'], $query, false, 'title');
        }

        // A plugin's backend is filled by a rebuild; until it has finished, the database answers.
        $backend = $state['status'] === SearchState::BUILDING ? $this->backends->database() : $this->backends->selected();
        try {
            $uuids = $backend->search($query);
        } catch (\Throwable $e) {
            $this->logger->error('Search backend {backend} failed; the database index answered: {message}', ['backend' => $backend->key(), 'message' => $e->getMessage(), 'exception' => $e]);
            $backend = $this->backends->database();
            $uuids = $backend->search($query);
        }
        $ids = $this->visible(array_slice(array_values(array_unique(array_filter($uuids, 'is_string'))), 0, self::MAX_RESULTS), $query);
        $page = array_slice($ids, $offset, $limit);
        $texts = $this->texts($page);
        $hits = [];
        foreach ($this->items->findManyById($page) as $item) {
            $hits[] = [
                'item' => $item,
                // The indexed title is the live one; the item's own may be an unpublished draft's.
                'title' => Snippet::marked($texts[$item->id]['title'] ?? $item->title, $query),
                'snippet' => Snippet::around($texts[$item->id]['text'] ?? '', $query),
            ];
        }

        return new SearchResults($hits, count($ids), $query, true, $backend->key());
    }

    /**
     * Ids of the ranked items a visitor may see, in rank order.
     *
     * @param list<string> $uuids
     *
     * @return list<int>
     */
    private function visible(array $uuids, SearchQuery $query): array
    {
        $bytes = [];
        foreach ($uuids as $uuid) {
            try {
                $bytes[] = IdGenerator::uuidToBytes($uuid);
            } catch (\InvalidArgumentException) {
                // A backend returned something that is not a UUID: ignore it.
            }
        }
        if ($bytes === []) {
            return [];
        }
        $typeIds = [];
        foreach ($this->types->all() as $type) {
            if ($type->isRoutable && ($query->types === [] || in_array($type->key, $query->types, true))) {
                $typeIds[] = $type->id;
            }
        }
        if ($typeIds === []) {
            return [];
        }
        // Content items only, with no join: the UUID index is then the one
        // the optimizer picks (joined to content_types, MariaDB scanned every
        // item of each type).
        $rows = $this->db->select(
            'SELECT i.`id`, i.`uuid` FROM ' . $this->db->quoteTable('content_items') . ' i'
            . ' WHERE i.`uuid` IN (' . implode(', ', array_fill(0, count($bytes), '?')) . ')'
            . ' AND i.`content_type_id` IN (' . implode(', ', array_fill(0, count($typeIds), '?')) . ')'
            . " AND i.`language_code` = ? AND i.`visibility` = 'public' AND " . LiveCondition::sql('i'),
            [...$bytes, ...$typeIds, $query->language, ...LiveCondition::bindings($this->clock)],
        );
        $byUuid = [];
        foreach ($rows as $row) {
            $byUuid[Row::string($row, 'uuid')] = Row::int($row, 'id');
        }
        $ids = [];
        foreach ($bytes as $uuid) {
            if (isset($byUuid[$uuid])) {
                $ids[] = $byUuid[$uuid];
            }
        }

        return $ids;
    }

    /**
     * The indexed title, and excerpt and body, of each item, for snippets.
     *
     * @param list<int> $ids
     *
     * @return array<int, array{title: string, text: string}>
     */
    private function texts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $texts = [];
        foreach ($this->db->table('search_documents')->select('content_item_id', 'title', 'excerpt', 'body')->whereIn('content_item_id', $ids)->get() as $row) {
            $texts[Row::int($row, 'content_item_id')] = ['title' => Row::string($row, 'title'), 'text' => trim(Row::string($row, 'excerpt') . "\n" . Row::string($row, 'body'))];
        }

        return $texts;
    }
}
