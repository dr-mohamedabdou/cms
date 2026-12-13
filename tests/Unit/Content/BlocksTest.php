<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Content\Block\BlockRenderer;
use Cms\Content\Block\ReusableBlockSource;
use Cms\Content\Block\Type\EmbedBlock;
use Cms\Content\ContentTwigExtension;
use Cms\Content\Html\HtmlSanitizer;
use Cms\Content\Markup\InlineMarkup;
use Cms\Contracts\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class BlocksTest extends TestCase
{
    /**
     * @return list<array<string, mixed>>
     */
    private static function normalize(mixed $input): array
    {
        return ContentFixtures::blockNormalizer()->normalize($input, 'en', new \DateTimeZone('UTC'));
    }

    /**
     * @return array<string, string>
     */
    private static function errors(mixed $input): array
    {
        try {
            self::normalize($input);
        } catch (ValidationException $e) {
            return $e->errors;
        }
        self::fail('No validation error.');
    }

    public function testNormalizesToStoredForm(): void
    {
        $blocks = self::normalize([
            '3' => ['type' => 'heading', 'attrs' => ['level' => '3', 'text' => ' Title ']],
            '7' => ['type' => 'paragraph', 'attrs' => ['text' => 'Body', 'extra' => 'dropped'], 'children' => []],
        ]);
        self::assertSame([
            ['type' => 'heading', 'v' => 1, 'attrs' => ['level' => '3', 'text' => 'Title']],
            ['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'Body']],
        ], $blocks);
    }

    public function testErrorsCarryBlockPaths(): void
    {
        self::assertSame(['0' => 'validation.content.block_type'], self::errors([['type' => 'script']]));
        self::assertSame(['1.attrs.text' => 'validation.required'], self::errors([['type' => 'separator'], ['type' => 'paragraph', 'attrs' => ['text' => '']]]));
        self::assertSame(['0.attrs.url' => 'validation.content.embed_url'], self::errors([['type' => 'embed', 'attrs' => ['url' => 'https://evil.example/v', 'title' => 'Video']]]));
        self::assertSame(['0' => 'validation.content.block_children'], self::errors([['type' => 'paragraph', 'attrs' => ['text' => 'x'], 'children' => [['type' => 'separator']]]]));
    }

    public function testPlacementRules(): void
    {
        self::assertSame(['0' => 'validation.content.block_placement'], self::errors([['type' => 'column']]));
        self::assertSame(['0' => 'validation.content.block_children'], self::errors([['type' => 'columns', 'children' => [['type' => 'column']]]]));
        self::assertSame(
            ['0.children.0.children.0' => 'validation.content.block_placement'],
            self::errors([['type' => 'columns', 'children' => [['type' => 'column', 'children' => [['type' => 'columns']]], ['type' => 'column']]]]),
        );
        $blocks = self::normalize([['type' => 'columns', 'children' => [
            ['type' => 'column', 'children' => [['type' => 'paragraph', 'attrs' => ['text' => 'Left']]]],
            ['type' => 'column'],
        ]]]);
        $children = $blocks[0]['children'] ?? null;
        self::assertIsArray($children);
        self::assertCount(2, $children);
        self::assertSame(['columns', 'embed', 'heading'], array_values(array_intersect(['columns', 'embed', 'heading'], ContentFixtures::blocks()->allowedIn(null))));
        self::assertNotContains('column', ContentFixtures::blocks()->allowedIn(null));
        self::assertNotContains('columns', ContentFixtures::blocks()->allowedIn('column'));
    }

    public function testBlockCountIsLimited(): void
    {
        self::assertSame(['' => 'validation.content.too_many_blocks'], self::errors(array_fill(0, 1001, ['type' => 'separator'])));
    }

    public function testEmbedSources(): void
    {
        self::assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', EmbedBlock::source('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1'));
        self::assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', EmbedBlock::source('https://youtu.be/dQw4w9WgXcQ'));
        self::assertSame('https://player.vimeo.com/video/76979871', EmbedBlock::source('https://vimeo.com/76979871'));
        self::assertNull(EmbedBlock::source('https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ'));
        self::assertNull(EmbedBlock::source('http://youtu.be/dQw4w9WgXcQ'));
    }

    public function testRendersBlocksSafely(): void
    {
        $reusable = new class implements ReusableBlockSource {
            public function blocks(string $uuid, bool $preview): array
            {
                // A reusable block that includes itself must not loop.
                return [['type' => 'paragraph', 'attrs' => ['text' => 'Shared']], ['type' => 'reusable_block', 'attrs' => ['ref' => [$uuid]]]];
            }
        };
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addExtension(new ContentTwigExtension(new InlineMarkup(), new HtmlSanitizer()));
        $renderer = new BlockRenderer(ContentFixtures::blocks(), $twig, $reusable, new NullLogger());

        $html = $renderer->render(self::normalize([
            ['type' => 'heading', 'attrs' => ['level' => '2', 'text' => '<b>Hi</b>']],
            ['type' => 'paragraph', 'attrs' => ['text' => '**Bold** <img src=x onerror=alert(1)>']],
            ['type' => 'list', 'attrs' => ['ordered' => '1', 'items' => "one\n\n*two*"]],
            ['type' => 'table', 'attrs' => ['caption' => 'Prices', 'header' => '1', 'rows' => "Item | Price\nTea | 5"]],
            ['type' => 'button', 'attrs' => ['text' => 'Go', 'url' => ['url' => '/contact', 'text' => ''], 'style' => 'primary']],
            ['type' => 'embed', 'attrs' => ['url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => 'Launch video']],
            ['type' => 'reusable_block', 'attrs' => ['ref' => '0190a8b2-0000-7000-8000-000000000001']],
        ]), 'en');
        $collapsed = (string) preg_replace('/\s+/', ' ', $html);

        self::assertStringContainsString('<h2>&lt;b&gt;Hi&lt;/b&gt;</h2>', $html);
        self::assertStringContainsString('<p><strong>Bold</strong> &lt;img src=x onerror=alert(1)&gt;</p>', $html);
        self::assertStringContainsString('<ol> <li>one</li> <li><em>two</em></li> </ol>', $collapsed);
        self::assertStringContainsString('<caption>Prices</caption>', $html);
        self::assertStringContainsString('<th scope="col">Item</th><th scope="col">Price</th>', $html);
        self::assertStringContainsString('<td>Tea</td><td>5</td>', $html);
        self::assertStringContainsString('href="/contact"', $html);
        self::assertStringContainsString('<iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ" title="Launch video"', $html);
        self::assertSame(1, substr_count($html, 'Shared'));
        self::assertStringNotContainsString('<img', $html);
    }

    public function testUnknownStoredBlocksAreSkipped(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views'), ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addExtension(new ContentTwigExtension(new InlineMarkup(), new HtmlSanitizer()));
        $reusable = new class implements ReusableBlockSource {
            public function blocks(string $uuid, bool $preview): ?array
            {
                return null;
            }
        };
        $renderer = new BlockRenderer(ContentFixtures::blocks(), $twig, $reusable, new NullLogger());
        self::assertSame("<hr>\n", $renderer->render([['type' => 'vendor/gone', 'attrs' => []], ['type' => 'separator', 'attrs' => []]], 'en'));
    }
}
