<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentPurged;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Seo\ItemSeoRepository;

/**
 * Keeps media_usage in step with content (ADR-026). An item uses every media
 * UUID found in the fields and blocks of its working and published
 * revisions, so a file cannot be deleted while a draft or the live page
 * shows it. Scanning for UUIDs, rather than for known field and block types,
 * also covers types that extensions add.
 *
 * @internal
 */
final readonly class MediaUsageTracker
{
    public const string SUBJECT = 'content';
    public const string CONTEXT = 'revisions';

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private MediaRepository $media, private RevisionRepository $revisions, private ItemSeoRepository $seo) {}

    public function onIndexed(ContentIndexed $event): void
    {
        $item = $event->item;
        $uuids = [];
        foreach (array_unique(array_filter([$item->currentRevisionId, $item->publishedRevisionId])) as $revisionId) {
            $revision = $this->revisions->find($revisionId);
            if ($revision !== null) {
                self::collect($revision->fields, $uuids);
                self::collect($revision->blocks, $uuids);
            }
        }
        $image = $this->seo->find($item->id)->image;
        if ($image !== null) {
            $uuids[$image] = true;
        }
        $this->media->replaceUsage(self::SUBJECT, $item->id, self::CONTEXT, $this->media->idsOf(array_keys($uuids)));
    }

    public function onPurged(ContentPurged $event): void
    {
        $this->media->forgetSubject(self::SUBJECT, $event->itemId);
    }

    /**
     * Every UUID-shaped string in a stored value (fields, blocks or settings).
     *
     * @return list<string>
     */
    public static function uuidsIn(mixed $value): array
    {
        $uuids = [];
        self::collect($value, $uuids);

        return array_keys($uuids);
    }

    /**
     * @param array<string, true> $uuids
     */
    private static function collect(mixed $value, array &$uuids): void
    {
        if (is_string($value)) {
            if (strlen($value) === 36 && preg_match(self::UUID, $value) === 1) {
                $uuids[$value] = true;
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $entry) {
                self::collect($entry, $uuids);
            }
        }
    }
}
