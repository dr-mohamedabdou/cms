<?php

declare(strict_types=1);

namespace Cms\Media;

/**
 * The title, alt text and caption of a media item in one language.
 */
final readonly class MediaText
{
    public function __construct(
        public string $title = '',
        public string $alt = '',
        public string $caption = '',
    ) {}

    public function isEmpty(): bool
    {
        return $this->title === '' && $this->alt === '' && $this->caption === '';
    }
}
