<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A YouTube or Vimeo video (ADR-025), embedded from youtube-nocookie.com or
 * player.vimeo.com. `title` names the frame for screen readers.
 */
final class EmbedBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'embed';
    }

    public function attributes(): array
    {
        return [
            self::field('url', 'text', true, ['max_length' => 500]),
            self::field('title', 'text', true, ['max_length' => 191]),
        ];
    }

    public function validate(array $attrs): array
    {
        return is_string($attrs['url'] ?? null) && self::source($attrs['url']) !== null ? [] : ['url' => 'validation.content.embed_url'];
    }

    /**
     * The frame URL for a YouTube or Vimeo page URL, or null when the URL is not one.
     */
    public static function source(string $url): ?string
    {
        $patterns = [
            '/^https:\/\/(?:www\.|m\.)?youtube\.com\/watch\?(?:[^#]*&)?v=([A-Za-z0-9_-]{11})(?:[&#].*)?$/D' => 'https://www.youtube-nocookie.com/embed/%s',
            '/^https:\/\/youtu\.be\/([A-Za-z0-9_-]{11})(?:[?#].*)?$/D' => 'https://www.youtube-nocookie.com/embed/%s',
            '/^https:\/\/(?:www\.)?youtube\.com\/(?:embed|shorts)\/([A-Za-z0-9_-]{11})(?:[?#].*)?$/D' => 'https://www.youtube-nocookie.com/embed/%s',
            '/^https:\/\/(?:www\.)?vimeo\.com\/(\d{1,12})(?:[?#\/].*)?$/D' => 'https://player.vimeo.com/video/%s',
            '/^https:\/\/player\.vimeo\.com\/video\/(\d{1,12})(?:[?#].*)?$/D' => 'https://player.vimeo.com/video/%s',
        ];
        foreach ($patterns as $pattern => $frame) {
            if (preg_match($pattern, $url, $m) === 1) {
                return sprintf($frame, $m[1]);
            }
        }

        return null;
    }
}
