<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\PluginContext;

/**
 * Checks live pages and keeps the audit current (ADR-041). When a page
 * appears, disappears or moves, the pages that link to it are checked
 * again too (at most MAX_LINKERS; the hourly pass covers the rest).
 *
 * @phpstan-import-type Page from Store
 */
final readonly class Auditor
{
    public const int MAX_LINKERS = 50;

    private Store $store;

    public function __construct(private PluginContext $context)
    {
        $this->store = new Store($context);
    }

    /** Checks an item after a change: stores its findings, or forgets it when it is not live. */
    public function refresh(string $uuid): void
    {
        $uuid = strtolower($uuid);
        $before = $this->store->page($uuid);
        $item = $this->context->content()->live($uuid);
        $after = $item === null ? null : $this->checkItem($item);
        if ($after === null) {
            $this->store->forget($uuid);
        }
        if ($before === null && $after === null) {
            return;
        }
        if (($before === null) !== ($after === null)) {
            // A page that appears or disappears changes whether its translations have one.
            foreach ($this->translations($item ?? $this->context->content()->find($uuid)) as $translation) {
                if ($this->store->page($translation) !== null) {
                    $this->recheck($translation);
                }
            }
        }
        if ($before !== null && $after !== null && $before['path'] === $after['path']) {
            return;
        }
        $hashes = array_unique(array_filter([$before === null ? null : Checks::pathHash($before['path']), $after === null ? null : Checks::pathHash($after['path'])]));
        $linkers = $this->store->linkers($uuid, null, self::MAX_LINKERS);
        foreach ($hashes as $hash) {
            $linkers = array_merge($linkers, $this->store->linkers(null, $hash, self::MAX_LINKERS));
        }
        foreach (array_slice(array_values(array_unique($linkers)), 0, self::MAX_LINKERS) as $linker) {
            if ($linker !== $uuid) {
                $this->recheck($linker);
            }
        }
    }

    /**
     * Checks a live item given in the representation of ContentAccess::live()
     * and stores what was found. Null when the item has no public address.
     *
     * @param array<string, mixed> $item
     *
     * @return Page|null
     */
    public function checkItem(array $item): ?array
    {
        $uuid = is_string($item['uuid'] ?? null) ? $item['uuid'] : '';
        $path = is_string($item['path'] ?? null) ? $item['path'] : null;
        if ($uuid === '' || $path === null) {
            return null;
        }
        $result = (new Checks($this->context))->check($item);
        $findings = $result['findings'];
        $links = $result['links'];
        $mapping = (new Canonicals($this->context))->forItem($uuid);
        if ($mapping !== null && $mapping['target_item'] !== null) {
            $links[] = ['target_item' => $mapping['target_item'], 'path_hash' => hash('sha256', 'canonical:' . $mapping['target_item'])];
            if ((new Canonicals($this->context))->address($mapping) === null) {
                $findings[] = Checks::finding('canonical_unavailable');
            }
        }
        $page = [
            'item' => $uuid,
            'type' => is_string($item['type'] ?? null) ? $item['type'] : '',
            'language' => is_string($item['language'] ?? null) ? $item['language'] : '',
            'title' => mb_substr($result['title'], 0, 191),
            'path' => mb_substr($path, 0, 1000),
            'title_hash' => hash('sha256', mb_strtolower(trim($result['title']))),
            'description_hash' => $result['description'] === '' ? null : hash('sha256', mb_strtolower($result['description'])),
        ];
        $this->store->save($page, $findings, $links);

        return $page;
    }

    /**
     * The UUIDs of an item's translations, from its representation.
     *
     * @param array<string, mixed>|null $item
     *
     * @return list<string>
     */
    private function translations(?array $item): array
    {
        $translations = $item['translations'] ?? [];
        $translations = is_object($translations) ? get_object_vars($translations) : (is_array($translations) ? $translations : []);

        return array_values(array_filter($translations, 'is_string'));
    }

    /** Checks one page again without following its linkers. */
    private function recheck(string $uuid): void
    {
        $item = $this->context->content()->live($uuid);
        if ($item === null || $this->checkItem($item) === null) {
            $this->store->forget($uuid);
        }
    }
}
