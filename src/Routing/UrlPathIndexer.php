<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentPurged;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Type\ContentTypeSaved;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Log\LoggerInterface;

/**
 * Keeps url_paths in step with content (ADR-027). It runs inside the save
 * transaction, so a path that is reserved or already another item's makes
 * the save fail with an error on the slug. When an item's path changes, its
 * descendants' paths follow and the old paths become redirects.
 *
 * @internal
 */
final readonly class UrlPathIndexer
{
    public function __construct(
        private Connection $db,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private PathBuilder $paths,
        private UrlPathRepository $urls,
        private ReservedPaths $reserved,
        private UrlGenerator $generator,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws ValidationException
     */
    public function onIndexed(ContentIndexed $event): void
    {
        $type = $this->types->findById($event->item->typeId);
        if ($type !== null) {
            $this->assign($event->item, $type, true);
        }
    }

    public function onPurged(ContentPurged $event): void
    {
        $this->urls->forget(UrlPathRepository::CONTENT, $event->itemId);
        $this->generator->forget();
    }

    /**
     * A type's URL base may have changed: rebuild its items' paths. An item
     * whose new path is taken keeps its old one.
     */
    public function onTypeSaved(ContentTypeSaved $event): void
    {
        $type = $event->type;
        $this->db->transaction(function () use ($type): void {
            foreach ($this->db->table('content_items')->select('id')->where('content_type_id', $type->id)->whereNull('parent_id')->orderBy('id')->get() as $row) {
                $item = $this->items->findById(Row::int($row, 'id'));
                if ($item !== null) {
                    $this->assign($item, $type, false);
                }
            }
        });
    }

    /**
     * @throws ValidationException when $strict and the path cannot be used
     */
    private function assign(ContentItem $item, ContentType $type, bool $strict): void
    {
        $segments = $this->paths->segments($item, $type);
        if ($segments === []) {
            return;
        }
        $path = '/' . implode('/', $segments);
        $error = null;
        if (strlen($path) > PathBuilder::MAX_LENGTH) {
            $error = 'validation.content.path_too_long';
        } elseif (PathBuilder::slugIsFirst($item, $type) && $this->reserved->isReserved($item->language, $item->slug)) {
            $error = 'validation.content.path_reserved';
        }
        try {
            $changed = $error === null && $this->urls->setCanonical(UrlPathRepository::CONTENT, $item->id, $item->language, $path);
        } catch (PathTakenException) {
            $error = 'validation.content.path_taken';
            $changed = false;
        }
        if ($error !== null) {
            if ($strict) {
                throw ValidationException::single('slug', $error);
            }
            $this->logger->warning('An item kept its previous path.', ['item' => $item->uuid, 'path' => $path, 'error' => $error]);

            return;
        }
        if (!$changed) {
            return;
        }
        $this->generator->forget();
        foreach ($this->db->table('content_items')->select('id')->where('parent_id', $item->id)->orderBy('id')->get() as $row) {
            $child = $this->items->findById(Row::int($row, 'id'));
            if ($child !== null) {
                $this->assign($child, $type, $strict);
            }
        }
    }
}
