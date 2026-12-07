<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Contracts\Site\SiteContext;

/**
 * Turns media items into template data: URLs (built at render time from the
 * site URL, ADR-014), texts in a language and `srcset` entries. Private items
 * get the authorized file route.
 *
 * @internal
 */
final readonly class MediaPresenter
{
    public function __construct(private SiteContext $site) {}

    public function url(MediaItem $item, ?MediaVariant $variant = null): string
    {
        if ($item->isPrivate()) {
            return $this->site->url('/admin/media/' . $item->uuid . '/file' . ($variant === null ? '' : '/' . $variant->name));
        }

        return $this->site->url('/media/' . ($variant === null ? $item->path : $variant->path));
    }

    /**
     * @return array{uuid: string, kind: string, extension: string, mime: string, size: int, private: bool, url: string, thumb: ?string, width: ?int, height: ?int, title: string, alt: string, caption: string, name: string, srcset: string, has_alt: bool}
     */
    public function present(MediaItem $item, string $language): array
    {
        $text = $item->text($language, $this->site->defaultLanguage);
        $thumb = null;
        $srcset = [];
        if ($item->isImage()) {
            $small = $item->variants['thumb'] ?? $item->variantFor(320);
            $thumb = $this->url($item, $small);
            foreach ($item->variants as $variant) {
                $srcset[] = $this->url($item, $variant) . ' ' . max($variant->width, 1) . 'w';
            }
            if ($srcset !== [] && $item->width !== null) {
                $srcset[] = $this->url($item) . ' ' . $item->width . 'w';
            }
        }

        return [
            'uuid' => $item->uuid,
            'kind' => $item->kind,
            'extension' => $item->extension,
            'mime' => $item->mime,
            'size' => $item->size,
            'private' => $item->isPrivate(),
            'url' => $this->url($item),
            'thumb' => $thumb,
            'width' => $item->width,
            'height' => $item->height,
            'title' => $item->title($language, $this->site->defaultLanguage),
            'alt' => $text->alt,
            'caption' => $text->caption,
            'name' => $item->originalName,
            'srcset' => implode(', ', $srcset),
            'has_alt' => $item->hasAltText(),
        ];
    }
}
