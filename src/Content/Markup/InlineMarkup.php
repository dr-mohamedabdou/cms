<?php

declare(strict_types=1);

namespace Cms\Content\Markup;

/**
 * The inline markup of rich-text fields (ADR-025): `**bold**`, `*italic*`,
 * `[text](target)` and line breaks. A backslash escapes `*`, `[`, `]` and
 * itself. The text is HTML-escaped before it is parsed, so the output holds
 * only the tags this class writes and no sanitizer is needed.
 *
 * Link targets are https, http, mailto and tel URLs, site-relative paths
 * (`/about`) and fragments (`#top`). Anything else stays literal text.
 */
final class InlineMarkup
{
    public const int MAX_TARGET_LENGTH = 2048;

    private const string LINK = '/\[([^\[\]\n]{1,500})\]\(([^()\s]{1,2048})\)/u';
    private const string BOLD = '/\*\*(?=\S)(.+?)(?<=\S)\*\*/u';
    private const string ITALIC = '/(?<![\*\w])\*(?=[^\s\*])(.+?)(?<=[^\s\*])\*(?![\*\w])/u';

    public function toHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        [$text, $escapes] = $this->protectEscapes($text);
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        $links = [];
        $html = (string) preg_replace_callback(self::LINK, function (array $m) use (&$links): string {
            $target = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!self::isAllowedTarget($target)) {
                return $m[0];
            }
            $links[] = '<a href="' . htmlspecialchars($target, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '">' . $this->emphasis($m[1]) . '</a>';

            return "\u{E000}" . (count($links) - 1) . "\u{E001}";
        }, $html);

        $html = $this->emphasis($html);
        $html = (string) preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', static fn(array $m): string => $links[(int) $m[1]] ?? '', $html);
        $html = self::balance($html);
        $html = str_replace("\n", "<br>\n", $html);

        return strtr($html, $escapes);
    }

    /**
     * Link targets in the text that are not allowed, for validation messages.
     *
     * @return list<string>
     */
    public function invalidTargets(string $text): array
    {
        [$text] = $this->protectEscapes($text);
        // Looser than LINK, so `[a](javascript:alert(1))`, which LINK leaves as text, is still reported.
        preg_match_all('/\[[^\[\]\n]{1,500}\]\(([^\s)]*)(\)?)/u', $text, $matches, PREG_SET_ORDER);
        $invalid = [];
        foreach ($matches as $match) {
            $target = $match[1];
            if ($match[2] === '' || str_contains($target, '(') || !self::isAllowedTarget($target)) {
                $invalid[] = $target;
            }
        }

        return $invalid;
    }

    /**
     * The text with the markup removed, for titles, excerpts and search.
     */
    public function toPlainText(string $text): string
    {
        $html = $this->toHtml($text);

        return html_entity_decode(strip_tags(str_replace("<br>\n", "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function isAllowedTarget(string $target): bool
    {
        if ($target === '' || strlen($target) > self::MAX_TARGET_LENGTH || preg_match('/[\x00-\x20\x7F]/', $target) === 1) {
            return false;
        }
        if ($target[0] === '#') {
            return true;
        }
        if ($target[0] === '/') {
            return !str_starts_with($target, '//') && !str_contains($target, '\\');
        }
        if (preg_match('/^https?:\/\//i', $target) === 1) {
            // A host (letters in any script, digits, dots, hyphens, an optional port), then a path, query or fragment.
            return preg_match('/^https?:\/\/[\p{L}\p{N}](?:[\p{L}\p{N}.\-]*[\p{L}\p{N}])?(?::\d{1,5})?(?:[\/?#]\S*)?$/iDu', $target) === 1;
        }
        if (preg_match('/^mailto:[^\s@]+@[^\s@]+$/iD', $target) === 1) {
            return true;
        }

        return preg_match('/^tel:\+?[0-9().\- ]{3,32}$/iD', $target) === 1;
    }

    /**
     * Nests `strong` and `em` properly: `***both***` matches bold around
     * `*both`, then italic across its end, which would give
     * `<strong><em>both</strong></em>`. A tag closed out of order closes the
     * tags opened inside it and opens them again after it.
     */
    private static function balance(string $html): string
    {
        $open = [];
        $html = (string) preg_replace_callback('#<(/?)(strong|em)>#', static function (array $m) use (&$open): string {
            if ($m[1] === '') {
                $open[] = $m[2];

                return $m[0];
            }
            $reopen = [];
            $out = '';
            while ($open !== [] && end($open) !== $m[2]) {
                $tag = (string) array_pop($open);
                $out .= '</' . $tag . '>';
                $reopen[] = $tag;
            }
            array_pop($open);
            $out .= $m[0];
            foreach (array_reverse($reopen) as $tag) {
                $out .= '<' . $tag . '>';
                $open[] = $tag;
            }

            return $out;
        }, $html);

        return (string) preg_replace('#<(strong|em)></\1>#', '', $html);
    }

    private function emphasis(string $html): string
    {
        $html = (string) preg_replace(self::BOLD, '<strong>$1</strong>', $html);

        return (string) preg_replace(self::ITALIC, '<em>$1</em>', $html);
    }

    /**
     * Replaces backslash escapes with private-use placeholders.
     *
     * @return array{0: string, 1: array<string, string>} the text and placeholder => output
     */
    private function protectEscapes(string $text): array
    {
        $map = ['\\\\' => "\u{E010}", '\\*' => "\u{E011}", '\\[' => "\u{E012}", '\\]' => "\u{E013}"];
        $output = ["\u{E010}" => '\\', "\u{E011}" => '*', "\u{E012}" => '[', "\u{E013}" => ']'];
        // Private-use characters typed by the user are dropped so they cannot forge a placeholder.
        $text = (string) preg_replace('/[\x{E000}-\x{E01F}]/u', '', $text);

        return [strtr($text, $map), $output];
    }
}
