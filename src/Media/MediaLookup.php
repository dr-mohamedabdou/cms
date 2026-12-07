<?php

declare(strict_types=1);

namespace Cms\Media;

/**
 * Checks media references from content fields and blocks.
 *
 * @internal
 */
final readonly class MediaLookup
{
    public function __construct(private MediaRepository $media) {}

    /**
     * Whether every UUID names a public item of one of the kinds.
     *
     * @param list<string> $uuids
     * @param list<string> $kinds
     */
    public function allUsable(array $uuids, array $kinds): bool
    {
        return $uuids === [] || count($this->media->existing($uuids, $kinds, true)) === count(array_unique($uuids));
    }
}
