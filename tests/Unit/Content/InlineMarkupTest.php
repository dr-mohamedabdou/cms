<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Content\Markup\InlineMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InlineMarkupTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function conversions(): iterable
    {
        yield 'plain text is escaped' => ['<script>alert("x")</script> & co', '&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; co'];
        yield 'bold and italic' => ['**bold** and *it*', '<strong>bold</strong> and <em>it</em>'];
        yield 'arithmetic is not italic' => ['2*3*4 = 24', '2*3*4 = 24'];
        yield 'https link' => ['[site](https://example.com/a?b=1&c=2)', '<a href="https://example.com/a?b=1&amp;c=2">site</a>'];
        yield 'relative link inside bold' => ['**[About](/about)**', '<strong><a href="/about">About</a></strong>'];
        yield 'fragment' => ['[top](#top)', '<a href="#top">top</a>'];
        yield 'mailto and tel' => ['[m](mailto:a@example.com) [t](tel:+20100)', '<a href="mailto:a@example.com">m</a> <a href="tel:+20100">t</a>'];
        yield 'arabic url and text' => ['[مصر](https://ar.wikipedia.org/wiki/مصر)', '<a href="https://ar.wikipedia.org/wiki/مصر">مصر</a>'];
        yield 'javascript stays text' => ['[x](javascript:alert(1))', '[x](javascript:alert(1))'];
        yield 'data url stays text' => ['[x](data:text/html,hi)', '[x](data:text/html,hi)'];
        yield 'protocol-relative stays text' => ['[x](//evil.example)', '[x](//evil.example)'];
        yield 'userinfo host stays text' => ['[x](https://good.example@evil.example)', '[x](https://good.example@evil.example)'];
        yield 'quote in target cannot break out' => ['[x](https://e.example/"onmouseover=1)', '<a href="https://e.example/&quot;onmouseover=1">x</a>'];
        yield 'escapes' => ['a\\*b\\* \\[c\\] \\\\', 'a*b* [c] \\'];
        yield 'line breaks' => ["one\r\ntwo", "one<br>\ntwo"];
        yield 'forged placeholder is dropped' => ["\u{E000}0\u{E001}", '0'];
    }

    #[DataProvider('conversions')]
    public function testConvertsMarkup(string $input, string $expected): void
    {
        self::assertSame($expected, (new InlineMarkup())->toHtml($input));
    }

    public function testReportsInvalidTargets(): void
    {
        $markup = new InlineMarkup();
        self::assertSame(['javascript:alert(1'], $markup->invalidTargets('[a](https://ok.example) [b](javascript:alert(1))'));
        self::assertSame([], $markup->invalidTargets('no links, [brackets] and (parentheses)'));
        self::assertSame(['https://e.example/a'], $markup->invalidTargets('[unclosed](https://e.example/a and more'));
    }

    public function testPlainText(): void
    {
        self::assertSame("Read the guide & more\nnow", (new InlineMarkup())->toPlainText("Read **the** [guide](/g) & more\nnow"));
    }
}
