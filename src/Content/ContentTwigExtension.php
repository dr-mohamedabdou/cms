<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Content\Block\Type\EmbedBlock;
use Cms\Content\Block\Type\TableBlock;
use Cms\Content\Html\HtmlSanitizer;
use Cms\Content\Markup\InlineMarkup;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig helpers for content templates: `inline_markup` renders rich-text
 * markup (it escapes first, so the output is safe), `sanitize_html` cleans
 * the `html` block's HTML with the allow-list policy, `table_rows` splits a
 * table block's rows and `embed_src` gives a video's frame URL.
 *
 * @internal
 */
final class ContentTwigExtension extends AbstractExtension
{
    public function __construct(private readonly InlineMarkup $markup, private readonly HtmlSanitizer $sanitizer) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('inline_markup', fn(mixed $text): string => is_string($text) ? $this->markup->toHtml($text) : '', ['is_safe' => ['html']]),
            // The html block: sanitized again on render, so a stricter policy reaches HTML stored earlier (ADR-032).
            new TwigFilter('sanitize_html', fn(mixed $html): string => is_string($html) ? $this->sanitizer->sanitize($html) : '', ['is_safe' => ['html']]),
            new TwigFilter('table_rows', static fn(mixed $text): array => is_string($text) ? TableBlock::rows($text) : []),
            new TwigFilter('markup_lines', static fn(mixed $text): array => is_string($text) ? array_values(array_filter(array_map(trim(...), explode("\n", $text)), static fn(string $l): bool => $l !== '')) : []),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('embed_src', static fn(mixed $url): ?string => is_string($url) ? EmbedBlock::source($url) : null),
        ];
    }
}
