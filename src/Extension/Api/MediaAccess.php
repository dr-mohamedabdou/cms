<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Read-only access to public media items (capability media.read, ADR-040),
 * for labelling downloads and describing files in structured data.
 *
 * @api
 */
interface MediaAccess
{
    /**
     * A public media item with its texts in $language: "uuid", "kind"
     * (image, document, audio or video), "extension", "mime", "size" (bytes),
     * "url" (absolute), "title", "alt", and "width" and "height" (null for
     * files other than images). Null for an unknown UUID or a private item.
     *
     * @return array{uuid: string, kind: string, extension: string, mime: string, size: int, url: string, title: string, alt: string, width: ?int, height: ?int}|null
     */
    public function find(string $uuid, string $language): ?array;
}
