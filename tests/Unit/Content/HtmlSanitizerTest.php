<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Content\Html\HtmlSanitizer;
use Cms\Content\Markup\InlineMarkup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(HtmlSanitizer::class)]
final class HtmlSanitizerTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function payloads(): array
    {
        return [
            'script' => ['<script>alert(1)</script>ok'],
            'script uppercase' => ['<SCRIPT SRC=//x.example/x.js></SCRIPT>ok'],
            'onerror' => ['<img src="/a.png" onerror="alert(1)">'],
            'onclick' => ['<p onclick="alert(1)">x</p>'],
            'onmouseover unquoted' => ['<a onmouseover=alert(1) href="/x">x</a>'],
            'javascript link' => ['<a href="javascript:alert(1)">x</a>'],
            'javascript mixed case' => ['<a href="JaVaScRiPt:alert(1)">x</a>'],
            'javascript entity' => ['<a href="&#106;avascript:alert(1)">x</a>'],
            'javascript hex entity' => ['<a href="&#x6A;avascript:alert(1)">x</a>'],
            'javascript newline' => ["<a href=\"java\nscript:alert(1)\">x</a>"],
            'javascript tab' => ["<a href=\"java\tscript:alert(1)\">x</a>"],
            'javascript leading space' => ['<a href=" javascript:alert(1)">x</a>'],
            'vbscript' => ['<a href="vbscript:msgbox(1)">x</a>'],
            'data link' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            'data image' => ['<img src="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=">'],
            'svg onload' => ['<svg onload="alert(1)"><circle r="1"/></svg>ok'],
            'svg script' => ['<svg><script>alert(1)</script></svg>ok'],
            'math' => ['<math><mtext><img src=x onerror=alert(1)></mtext></math>ok'],
            'iframe' => ['<iframe src="https://evil.example"></iframe>ok'],
            'iframe srcdoc' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>ok'],
            'object' => ['<object data="x.swf"></object>ok'],
            'embed' => ['<embed src="x.swf">ok'],
            'form' => ['<form action="https://evil.example"><input name="p"><button>Go</button></form>ok'],
            'style element' => ['<style>body{background:url(javascript:alert(1))}</style>ok'],
            'style attribute' => ['<p style="background:url(javascript:alert(1))">x</p>'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">ok'],
            'base' => ['<base href="https://evil.example/">ok'],
            'link stylesheet' => ['<link rel="stylesheet" href="https://evil.example/x.css">ok'],
            'template' => ['<template><script>alert(1)</script></template>ok'],
            'noscript' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>ok'],
            'details ontoggle' => ['<details open ontoggle="alert(1)"><summary>x</summary></details>'],
            'video' => ['<video src="x" onerror="alert(1)"></video>ok'],
            'formaction' => ['<button formaction="javascript:alert(1)">x</button>ok'],
            'unclosed attribute' => ['<p title="x><script>alert(1)</script>">y</p>'],
            'comment trick' => ['<!--<img src="--><img src=x onerror=alert(1)//">'],
            'img http' => ['<img src="http://tracker.example/p.gif">'],
        ];
    }

    #[DataProvider('payloads')]
    public function testPayloadsAreNeutralised(string $payload): void
    {
        $sanitizer = new HtmlSanitizer();
        $clean = $sanitizer->sanitize($payload);
        // Elements are checked in the markup as written: text such as "&lt;script" is harmless.
        $lower = strtolower($clean);
        foreach (['<script', '<iframe', '<svg', '<math', '<object', '<embed', '<form', '<input', '<button', '<style', '<meta', '<base', '<link', '<template', '<video', ' style=', ' srcdoc=', ' formaction='] as $needle) {
            self::assertStringNotContainsString($needle, $lower, $payload . ' => ' . $clean);
        }
        // URLs are checked decoded, as a browser reads them.
        preg_match_all('/\s(?:href|src|cite)="([^"]*)"/i', $clean, $urls);
        foreach ($urls[1] as $url) {
            $url = strtolower(preg_replace('/[\x00-\x20]/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5)) ?? '');
            self::assertDoesNotMatchRegularExpression('/^(javascript|vbscript|data):|^http:\/\/tracker/', $url, $payload . ' => ' . $clean);
        }
        self::assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+\s*=/i', $clean, 'No event handler attribute survives');
        self::assertSame($clean, $sanitizer->sanitize($clean), 'Sanitizing is idempotent, so stored HTML is stable on save and render');
    }

    public function testAllowedStructureSurvives(): void
    {
        $html = '<h2 id="top">Title</h2><p class="lead" dir="rtl" lang="ar">مرحبا <strong>بكم</strong> <a href="/about">عن</a></p>'
            . '<ul><li>One</li></ul><table><caption>C</caption><tr><th scope="col">H</th></tr><tr><td colspan="2">D</td></tr></table>'
            . '<figure><img src="/media/a.png" alt="A" width="10" height="10"><figcaption>F</figcaption></figure>'
            . '<blockquote cite="https://example.com">Q</blockquote><pre><code>x &lt; y</code></pre>'
            . '<a href="https://example.com" target="_blank">e</a> <a href="mailto:a@example.com">m</a> <a href="tel:+1234">t</a>';
        $clean = html_entity_decode((new HtmlSanitizer())->sanitize($html), ENT_QUOTES | ENT_HTML5);

        foreach (['<h2 id="top">', '<p class="lead" dir="rtl" lang="ar">', '<strong>بكم</strong>', 'href="/about"', '<th scope="col">', '<td colspan="2">',
            'src="/media/a.png" alt="A" width="10" height="10"', '<figcaption>F</figcaption>', 'cite="https://example.com"', '<code>x < y</code>',
            'href="https://example.com" target="_blank" rel="noopener noreferrer"', 'href="mailto:a@example.com"', 'href="tel:+1234"'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
    }

    /**
     * Regression (CVE-2026-151736, fixed in symfony/html-sanitizer 7.4.27): unclosed
     * formatting elements made the sanitizer exhaust memory on PHP 8.4 and later.
     * Input at the length limit must be cleaned with a bounded amount of memory.
     */
    public function testUnclosedFormattingElementsUseBoundedMemory(): void
    {
        $tags = '<b><i><em><strong><u><s><small>';
        $html = str_repeat($tags, intdiv(HtmlSanitizer::MAX_LENGTH, strlen($tags)));
        self::assertLessThanOrEqual(HtmlSanitizer::MAX_LENGTH, strlen($html));

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $clean = (new HtmlSanitizer())->sanitize($html . 'end');
        $used = memory_get_peak_usage() - $before;

        self::assertStringNotContainsString('<script', $clean);
        self::assertLessThan(64 * 1024 * 1024, $used, sprintf('Sanitizing used %d bytes', $used));
    }

    /**
     * Regression: the hint under rich-text fields told editors to write
     * `_italic_`, which the markup has never supported (`*italic*`).
     */
    public function testTheMarkupHintMatchesTheMarkup(): void
    {
        $markup = new InlineMarkup();
        self::assertSame('<em>italic</em>', $markup->toHtml('*italic*'));
        self::assertSame('_italic_', $markup->toHtml('_italic_'));
        foreach (['en', 'ar'] as $locale) {
            $messages = require dirname(__DIR__, 3) . '/resources/lang/' . $locale . '/messages.php';
            self::assertIsArray($messages);
            $hint = $messages['content.markup_hint'] ?? '';
            self::assertIsString($hint);
            self::assertStringNotContainsString('_', preg_replace('/\(https:[^)]*\)/', '', $hint) ?? '', $locale);
            self::assertMatchesRegularExpression('/\*[^*\s][^*]*\*/u', $hint, $locale . ': italic is written with single asterisks');
        }
    }
}
