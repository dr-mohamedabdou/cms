<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Block\BlockRenderer;
use Cms\Content\Block\Type\HtmlBlock;
use Cms\Content\Html\HtmlBlockGuard;
use Cms\Content\Item\ContentItem;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Menus\RegionService;
use Cms\Tests\Support\ThemeFixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The raw-HTML block (ADR-032): sanitized on save and on render, and only
 * holders of content.html_raw may add or change one.
 */
#[CoversClass(HtmlBlock::class)]
#[CoversClass(HtmlBlockGuard::class)]
final class HtmlBlockTest extends ContentTestCase
{
    private const string UNSAFE = '<h2 onclick="alert(1)">Hours</h2><script>alert(1)</script><p>Open <a href="javascript:alert(1)">daily</a></p>';
    private const string CLEAN = '<h2>Hours</h2><p>Open <a rel="noopener noreferrer">daily</a></p>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testHtmlIsSanitizedOnSaveAndOnRender(): void
    {
        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $page = $this->page('Opening hours', 'en', ['blocks' => [self::html(self::UNSAFE)]]);
        self::assertSame(self::CLEAN, $this->htmlOf($page)[0]);

        // HTML that reached storage some other way is cleaned again when it is shown.
        $html = $this->service(BlockRenderer::class)->render([self::html(self::UNSAFE)], 'en');
        self::assertStringContainsString('<h2>Hours</h2>', $html);
        self::assertStringNotContainsString('script', $html);
        self::assertStringNotContainsString('onclick', $html);
        self::assertStringNotContainsString('javascript:', $html);

        try {
            $this->page('Empty', 'en', ['blocks' => [self::html('<script>alert(1)</script>')]]);
            self::fail('HTML with nothing allowed in it is refused');
        } catch (ValidationException $e) {
            self::assertSame(['blocks.0.attrs.html' => 'validation.content.html_empty'], $e->errors);
        }
    }

    public function testOnlyHoldersOfThePermissionAddOrChangeHtml(): void
    {
        $admin = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);

        $this->actAs($editor);
        $this->assertRefused(fn() => $this->page('Mine', 'en', ['blocks' => [self::html('<p>Hi</p>')]]));
        $this->assertRefused(fn() => $this->page('Nested', 'en', ['blocks' => [['type' => 'columns', 'children' => [
            ['type' => 'column', 'children' => [self::html('<p>Hi</p>')]],
            ['type' => 'column', 'children' => []],
        ]]]]));

        $this->actAs($admin);
        $page = $this->page('Shared', 'en', ['blocks' => [self::paragraph('Intro'), self::html('<p>Kept</p>')]]);
        $revision = $this->content()->currentRevision($page)?->uuid;
        self::assertNotNull($revision);

        $this->actAs($editor);
        // Moving the html block and editing the text around it is allowed.
        $page = $this->content()->save($page->uuid, ['revision' => 1, 'blocks' => [self::html('<p>Kept</p>'), self::paragraph('Intro, edited')]]);
        self::assertSame(['<p>Kept</p>'], $this->htmlOf($page));
        // Changing it, duplicating it or adding another is not.
        $this->assertRefused(fn() => $this->content()->save($page->uuid, ['revision' => 2, 'blocks' => [self::html('<p>Changed</p>')]]));
        $this->assertRefused(fn() => $this->content()->save($page->uuid, ['revision' => 2, 'blocks' => [self::html('<p>Kept</p>'), self::html('<p>Kept</p>')]]));
        // Removing it is allowed, and so is restoring a revision that had it.
        $page = $this->content()->save($page->uuid, ['revision' => 2, 'blocks' => [self::paragraph('No HTML')]]);
        self::assertSame([], $this->htmlOf($page));
        $page = $this->content()->restoreRevision($page->uuid, $revision);
        self::assertSame(['<p>Kept</p>'], $this->htmlOf($page));
        // A translation copies its source's HTML.
        $translation = $this->content()->translate($page->uuid, 'ar');
        self::assertSame(['<p>Kept</p>'], $this->htmlOf($translation));
        // Saving without touching the blocks keeps them.
        $page = $this->content()->save($page->uuid, ['revision' => 4, 'title' => 'Renamed']);
        self::assertSame(['<p>Kept</p>'], $this->htmlOf($page));
    }

    public function testRegionBlocksFollowTheSameRule(): void
    {
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'base', ['regions' => ['sidebar' => 'Sidebar']]);
        $regions = $this->service(RegionService::class);

        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $regions->save('base', 'sidebar', 'en', [self::html('<p>Widget</p>')], ['all']);

        $this->actAs($this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        $regions->save('base', 'sidebar', 'en', [self::paragraph('Above'), self::html('<p>Widget</p>')], ['all', 'all']);
        $this->assertRefused(fn() => $regions->save('base', 'sidebar', 'en', [self::html('<p>Other</p>')], ['all']));
        $this->assertRefused(fn() => $regions->save('base', 'sidebar', 'ar', [self::html('<p>Widget</p>')], ['all']));
    }

    private function assertRefused(\Closure $action): void
    {
        try {
            $action();
            self::fail('Expected the html_raw permission to be required');
        } catch (AuthorizationException $e) {
            self::assertSame('content.html_raw', $e->permission);
        }
    }

    /**
     * @return list<string>
     */
    private function htmlOf(ContentItem $item): array
    {
        $html = [];
        foreach ($this->content()->currentRevision($item)->blocks ?? [] as $block) {
            if (($block['type'] ?? null) === 'html') {
                $attrs = $block['attrs'] ?? [];
                $html[] = is_array($attrs) && is_string($attrs['html'] ?? null) ? $attrs['html'] : '';
            }
        }

        return $html;
    }

    /**
     * @return array<string, mixed>
     */
    private static function html(string $html): array
    {
        return ['type' => 'html', 'attrs' => ['html' => $html]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'attrs' => ['text' => $text]];
    }
}
