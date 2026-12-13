<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

use Cms\Content\Block\AttributeNormalizerInterface;
use Cms\Content\Html\HtmlSanitizer;

/**
 * HTML written by hand (ADR-032). It is sanitized on save, here, and again
 * when it is rendered (`sanitize_html`). Adding or changing one needs
 * `content.html_raw` (HtmlBlockGuard).
 */
final class HtmlBlock extends AbstractBlockType implements AttributeNormalizerInterface
{
    public const string NAME = 'html';

    public function __construct(private readonly HtmlSanitizer $sanitizer) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function attributes(): array
    {
        return [self::field('html', 'textarea', true, ['rows' => 12, 'max_length' => HtmlSanitizer::MAX_LENGTH, 'code' => true])];
    }

    public function normalizeAttributes(array $attrs): array
    {
        $html = $this->sanitizer->sanitize(is_string($attrs['html'] ?? null) ? $attrs['html'] : '');
        if (trim(strip_tags($html, '<img><hr><br>')) === '') {
            return ['attrs' => ['html' => ''], 'errors' => ['html' => 'validation.content.html_empty']];
        }

        return ['attrs' => ['html' => $html], 'errors' => []];
    }
}
