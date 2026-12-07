<?php

declare(strict_types=1);

namespace Cms\Content\Type;

/**
 * Dispatched after a content type's settings are saved, so listeners can
 * follow changes such as a new URL base.
 */
final readonly class ContentTypeSaved
{
    public function __construct(public ContentType $type) {}
}
