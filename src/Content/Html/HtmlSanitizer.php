<?php

declare(strict_types=1);

namespace Cms\Content\Html;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonySanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The allow-list policy for HTML that users may store (ADR-032, SECURITY.md
 * §6): the `html` block. It runs on save and again on render, so a later,
 * stricter policy also applies to HTML stored before it.
 *
 * Allowed: text structure, headings, lists, tables, links, images, figures,
 * quotes, code and description lists, with `class`, `id`, `title`, `lang`
 * and `dir`, and the usual link, image and table attributes. Everything else
 * is removed: scripts, styles, frames, objects, forms, SVG and MathML (with
 * their content), event handlers and `style` attributes. Links may use
 * https, http, mailto and tel or be site paths; images https or site paths.
 *
 * @internal
 */
final class HtmlSanitizer
{
    public const int MAX_LENGTH = 100_000;

    private const array GLOBAL_ATTRIBUTES = ['class', 'id', 'title', 'lang', 'dir'];

    /** element => extra attributes */
    private const array ELEMENTS = [
        'p' => [], 'br' => [], 'hr' => [], 'div' => [], 'span' => [], 'section' => [], 'article' => [], 'aside' => [],
        'header' => [], 'footer' => [], 'nav' => [], 'main' => [], 'address' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [], 'small' => [], 'mark' => [], 'sub' => [], 'sup' => [],
        'abbr' => [], 'cite' => [], 'q' => ['cite'], 'dfn' => [], 'kbd' => [], 'samp' => [], 'var' => [], 'time' => ['datetime'],
        'code' => [], 'pre' => [], 'blockquote' => ['cite'], 'del' => ['datetime'], 'ins' => ['datetime'], 'bdi' => [], 'bdo' => [], 'wbr' => [],
        'ul' => [], 'ol' => ['start', 'reversed', 'type'], 'li' => ['value'], 'dl' => [], 'dt' => [], 'dd' => [],
        'table' => [], 'caption' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [],
        'th' => ['colspan', 'rowspan', 'scope', 'headers'], 'td' => ['colspan', 'rowspan', 'headers'], 'colgroup' => ['span'], 'col' => ['span'],
        'a' => ['href', 'hreflang', 'rel', 'target'], 'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding'],
        'figure' => [], 'figcaption' => [], 'details' => ['open'], 'summary' => [],
    ];

    /** Removed with their content, so no script or style text is left behind. */
    private const array DROPPED = ['script', 'style', 'template', 'noscript', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'svg', 'math', 'form', 'input', 'button', 'select', 'textarea', 'option', 'link', 'meta', 'base', 'title', 'head', 'audio', 'video', 'source', 'track', 'canvas'];

    private ?SymfonySanitizer $sanitizer = null;

    public function sanitize(string $html): string
    {
        return trim($this->sanitizer()->sanitize($html));
    }

    private function sanitizer(): SymfonySanitizer
    {
        if ($this->sanitizer === null) {
            $config = (new HtmlSanitizerConfig())
                ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
                ->allowRelativeLinks()
                ->allowMediaSchemes(['https'])
                ->allowRelativeMedias()
                ->withMaxInputLength(self::MAX_LENGTH);
            foreach (self::ELEMENTS as $element => $attributes) {
                $config = $config->allowElement($element, [...self::GLOBAL_ATTRIBUTES, ...$attributes]);
            }
            foreach (self::DROPPED as $element) {
                $config = $config->dropElement($element);
            }
            // A link that opens a new window cannot reach back to this page.
            $config = $config->forceAttribute('a', 'rel', 'noopener noreferrer');
            $this->sanitizer = new SymfonySanitizer($config);
        }

        return $this->sanitizer;
    }
}
