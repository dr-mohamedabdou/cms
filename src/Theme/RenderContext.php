<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Auth\User\User;
use Cms\Content\Item\ContentItem;
use Cms\I18n\Language;

/**
 * The page being rendered: its language, theme, nonce and SEO details.
 * One per request; the renderer sets it before rendering and the theme's
 * Twig functions read it.
 */
final class RenderContext
{
    public ?Language $language = null;
    public ?ThemeChain $theme = null;
    public string $basePath = '';
    public string $nonce = '';
    public string $path = '/';
    public ?User $user = null;
    public bool $staff = false;
    public ?ContentItem $item = null;

    /** Page title for <title>, without the site name. */
    public string $title = '';
    public string $description = '';
    public ?string $canonical = null;

    /** An absolute canonical URL set by a plugin (ADR-041), printed instead of $canonical. */
    public ?string $canonicalUrl = null;
    public bool $noindex = false;
    public bool $nofollow = false;

    /** The site discourages search engines (ADR-028): every page is noindex, nofollow. */
    public bool $discourage = false;

    /** Open Graph type: website or article. */
    public string $ogType = 'website';

    /** @var array{url: string, width: ?int, height: ?int, alt: string, mime: string}|null absolute social image */
    public ?array $image = null;

    /** @var array<mixed>|null the blocks of the item's body, so render_blocks() can tell them apart */
    public ?array $itemBlocks = null;

    /** @var list<array<string, mixed>> schema.org nodes for the page's JSON-LD graph */
    public array $structuredData = [];

    /** @var array<string, string> language code => site-relative URL of this page in that language */
    public array $alternates = [];

    public function languageCode(): string
    {
        return $this->language->code ?? 'en';
    }
}
