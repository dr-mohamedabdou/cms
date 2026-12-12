<?php

declare(strict_types=1);

namespace Cms\Api\Content;

use Cms\Auth\User\UserRepository;
use Cms\Content\ContentAccess;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Events\FilterRegistry;
use Cms\I18n\LanguageRepository;
use Cms\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * Content items in the REST API's representation (API_DOCUMENTATION.md
 * §2.2), also used for plugins (ContentAccess). Visitors and tokens without
 * `content.view` see live, public items of routable types, with their
 * published revision; holders of `content.view` see any item, with its
 * working revision. The representation passes through the
 * `api.content.resource` filter.
 */
final class ContentResource
{
    public const string FILTER = 'api.content.resource';

    /** @var array<int, ?ContentType> */
    private array $types = [];

    /** @var array<int, ?array{uuid: string, display_name: string}> */
    private array $authors = [];

    public function __construct(
        private readonly ContentItemRepository $items,
        private readonly ContentTypeRepository $typeRepository,
        private readonly RevisionRepository $revisions,
        private readonly TaxonomyRepository $taxonomies,
        private readonly ItemSeoRepository $seo,
        private readonly LanguageRepository $languages,
        private readonly UserRepository $users,
        private readonly UrlGenerator $urls,
        private readonly ContentAccess $access,
        private readonly FilterRegistry $filters,
        private readonly ClockInterface $clock,
    ) {}

    /** Whether the actor may read items that are not live and public. */
    public function privileged(): bool
    {
        return $this->access->canView();
    }

    /** Whether the actor may read $item. */
    public function readable(ContentItem $item): bool
    {
        if ($this->privileged()) {
            return true;
        }

        return $this->isPublic($item);
    }

    /** Live, public and of a routable type: what any visitor may read. */
    public function isPublic(ContentItem $item): bool
    {
        $type = $this->typeOf($item);

        return $type !== null && $type->isRoutable && !$item->isTrashed() && $item->visibility === 'public' && $item->isLive($this->clock->now());
    }

    public function find(string $uuid): ?ContentItem
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $item = $this->items->findByUuid($uuid);

        return $item !== null && $this->readable($item) ? $item : null;
    }

    public function typeOf(ContentItem $item): ?ContentType
    {
        return $this->types[$item->typeId] ??= $this->typeRepository->findById($item->typeId);
    }

    /**
     * @param list<ContentItem> $items
     *
     * @return list<array<string, mixed>>
     */
    public function many(array $items): array
    {
        $this->urls->prime($items);

        return array_map($this->present(...), $items);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ContentItem $item): array
    {
        $privileged = $this->privileged();
        $revisionId = $privileged ? ($item->currentRevisionId ?? $item->publishedRevisionId) : ($item->publishedRevisionId ?? $item->currentRevisionId);
        $revision = $revisionId === null ? null : $this->revisions->find($revisionId);
        $seo = $this->seo->find($item->id);
        $resource = [
            'uuid' => $item->uuid,
            'type' => $item->typeKey,
            'language' => $item->language,
            'direction' => $this->languages->find($item->language)->direction ?? 'ltr',
            'translations' => $this->translations($item, $privileged),
            'status' => $item->status,
            'visibility' => $item->visibility,
            'slug' => $item->slug,
            'path' => $this->isPublic($item) || $privileged ? $this->urls->item($item) : null,
            'title' => $revision->title ?? $item->title,
            'excerpt' => $revision->excerpt ?? '',
            'fields' => (object) ($revision->fields ?? []),
            'blocks' => $revision->blocks ?? [],
            'terms' => (object) $this->taxonomies->termUuidsFor($item->id),
            'seo' => ['title' => $seo->title, 'description' => $seo->description, 'noindex' => $seo->noindex],
            'author' => $this->author($item->ownerId),
            'parent' => $item->parentUuid,
            'published_at' => self::date($item->publishedAt),
            'updated_at' => self::date($item->updatedAt),
            'revision' => $item->revisionCount,
        ];
        if ($privileged) {
            $resource['publish_at'] = self::date($item->publishAt);
            $resource['unpublish_at'] = self::date($item->unpublishAt);
            $resource['created_at'] = self::date($item->createdAt);
        }
        $filtered = $this->filters->apply(self::FILTER, $resource, $item->uuid);
        if (!is_array($filtered)) {
            return $resource;
        }
        $result = [];
        foreach ($filtered as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        // A filter may add keys, but the identifying ones stay as they were.
        return array_merge($result, array_intersect_key($resource, array_flip(['uuid', 'type', 'language', 'status', 'revision'])));
    }

    public static function date(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @return object language => uuid, the item excluded
     */
    private function translations(ContentItem $item, bool $privileged): object
    {
        $result = [];
        foreach ($this->items->translations($item->translationGroup) as $language => $translation) {
            if ($translation->uuid !== $item->uuid && ($privileged || $this->isPublic($translation))) {
                $result[$language] = $translation->uuid;
            }
        }

        return (object) $result;
    }

    /**
     * @return array{uuid: string, display_name: string}|null
     */
    private function author(?int $userId): ?array
    {
        if ($userId === null) {
            return null;
        }
        if (!array_key_exists($userId, $this->authors)) {
            $user = $this->users->findById($userId);
            $this->authors[$userId] = $user === null ? null : ['uuid' => $user->uuid, 'display_name' => $user->displayName];
        }

        return $this->authors[$userId];
    }
}
