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
    public bool $noindex = false;

    /** @var array<string, string> language code => site-relative URL of this page in that language */
    public array $alternates = [];

    public function languageCode(): string
    {
        return $this->language->code ?? 'en';
    }
}
