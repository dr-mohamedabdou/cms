<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Admin\Content\PatternInsertion;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Pattern\BlockPattern;
use Cms\Content\Pattern\PatternLibrary;
use Cms\Content\Pattern\ReusablePatterns;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemePatterns;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeService;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Block patterns (ADR-032): published reusable blocks in the item's
 * language and the active theme's patterns, checked as a save would check
 * them, offered where they may go and inserted as a copy.
 */
#[CoversClass(PatternLibrary::class)]
#[CoversClass(ReusablePatterns::class)]
#[CoversClass(ThemePatterns::class)]
#[CoversClass(PatternInsertion::class)]
final class PatternTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
    }

    public function testPublishedReusableBlocksInTheLanguageArePatterns(): void
    {
        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $published = $this->content()->create('reusable_block', 'en', ['title' => 'Opening hours', 'blocks' => [self::paragraph('Open **daily**')]]);
        $this->service(WorkflowService::class)->apply($published->uuid, 'publish');
        $this->content()->create('reusable_block', 'en', ['title' => 'Draft only', 'blocks' => [self::paragraph('Not yet')]]);
        $arabic = $this->content()->create('reusable_block', 'ar', ['title' => 'ساعات العمل', 'blocks' => [self::paragraph('مفتوح يوميًا')]]);
        $this->service(WorkflowService::class)->apply($arabic->uuid, 'publish');

        $library = $this->service(PatternLibrary::class);
        $english = $library->all('en');
        self::assertSame(['reusable:' . $published->uuid], array_map(static fn(BlockPattern $p): string => $p->id, $english));
        self::assertSame('Opening hours', $english[0]->title);
        self::assertSame('paragraph', $english[0]->blocks[0]['type'] ?? null);
        self::assertSame(['reusable:' . $arabic->uuid], array_map(static fn(BlockPattern $p): string => $p->id, $library->all('ar')));
    }

    public function testTheActiveThemesPatternsAreCheckedAndChosenByLanguage(): void
    {
        $themes = $this->service(Paths::class)->extensions('themes');
        ThemeFixtures::write($themes, 'base', ['patterns' => [
            'hero' => ['en' => 'Hero', 'ar' => 'واجهة'],
            'broken' => ['en' => 'Broken'],
            'overridden' => ['en' => 'From the parent'],
        ]], [
            'patterns/hero.json' => json_encode(['blocks' => [['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'Welcome']], self::paragraph('Intro')]], JSON_THROW_ON_ERROR),
            'patterns/hero.ar.json' => json_encode(['blocks' => [['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'مرحبًا']]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            // Checked as a save would: an unknown block type, a heading without text.
            'patterns/broken.json' => json_encode(['blocks' => [['type' => 'script', 'attrs' => []], ['type' => 'heading', 'attrs' => ['level' => '2']]]], JSON_THROW_ON_ERROR),
            'patterns/overridden.json' => json_encode(['blocks' => [self::paragraph('Parent')]], JSON_THROW_ON_ERROR),
        ]);
        ThemeFixtures::write($themes, 'child', ['parent' => 'base', 'patterns' => ['overridden' => ['en' => 'From the child']]], [
            'patterns/overridden.json' => json_encode(['blocks' => [self::paragraph('Child')]], JSON_THROW_ON_ERROR),
        ]);
        // A pattern whose file is missing makes the manifest invalid.
        ThemeFixtures::write($themes, 'missing', ['patterns' => ['gone' => ['en' => 'Gone']]]);
        self::assertNull($this->service(ThemeRegistry::class)->find('missing'));

        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $this->service(ThemeService::class)->activate('child');
        $library = $this->service(PatternLibrary::class);

        $english = $library->all('en');
        self::assertSame(['theme:hero', 'theme:overridden'], array_map(static fn(BlockPattern $p): string => $p->id, $english));
        self::assertSame('Hero', $english[0]->title);
        self::assertCount(2, $english[0]->blocks);
        self::assertSame('From the child', $english[1]->title);
        self::assertSame('Child', self::attr($english[1]->blocks[0], 'text'));

        $arabic = $library->all('ar');
        self::assertSame('واجهة', $arabic[0]->title);
        self::assertSame('مرحبًا', self::attr($arabic[0]->blocks[0], 'text'), 'patterns/{key}.{language}.json is preferred');
        // Columns take only content blocks: a heading may go there, so the hero is offered; not inside a column's parent "columns".
        self::assertSame(['theme:hero', 'theme:overridden'], array_map(static fn(BlockPattern $p): string => $p->id, $library->available('en', 'column')));
        self::assertSame([], $library->available('en', 'columns'));
    }

    public function testTheDefaultThemesPatternsAreValidInBothLanguages(): void
    {
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $this->service(ThemeService::class)->activate('default');
        foreach (['en' => 'Call to action', 'ar' => 'دعوة إلى إجراء'] as $language => $title) {
            $patterns = $this->service(PatternLibrary::class)->all($language);
            self::assertSame(['theme:call_to_action', 'theme:two_columns'], array_map(static fn(BlockPattern $p): string => $p->id, $patterns), $language);
            self::assertSame($title, $patterns[0]->title);
        }
    }

    public function testAPatternWithHtmlIsOfferedOnlyWithThePermission(): void
    {
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'base', ['patterns' => ['raw' => ['en' => 'Raw']]], [
            'patterns/raw.json' => json_encode(['blocks' => [['type' => 'html', 'attrs' => ['html' => '<p onclick="x()">Hi</p><script>x()</script>']]]], JSON_THROW_ON_ERROR),
        ]);
        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $this->service(ThemeService::class)->activate('base');

        $offered = $this->service(PatternLibrary::class)->available('en', null);
        self::assertSame(['theme:raw'], array_map(static fn(BlockPattern $p): string => $p->id, $offered));
        self::assertSame('<p>Hi</p>', self::attr($offered[0]->blocks[0], 'html'), 'Sanitized as on save');

        $this->actAs($this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        self::assertSame([], $this->service(PatternLibrary::class)->available('en', null));
        self::assertNull($this->service(PatternLibrary::class)->find('theme:raw', 'en', null));
    }

    public function testInsertingAPatternInTheEditorAddsACopy(): void
    {
        $themes = $this->service(Paths::class)->extensions('themes');
        ThemeFixtures::write($themes, 'base', ['patterns' => ['hero' => ['en' => 'Hero'], 'raw' => ['en' => 'Raw']]], [
            'patterns/hero.json' => json_encode(['blocks' => [['type' => 'heading', 'attrs' => ['level' => '3', 'text' => 'Welcome']], self::paragraph('Intro')]], JSON_THROW_ON_ERROR),
            'patterns/raw.json' => json_encode(['blocks' => [['type' => 'html', 'attrs' => ['html' => '<p>Hi</p>']]]], JSON_THROW_ON_ERROR),
        ]);
        $admin = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $this->service(ThemeService::class)->activate('base');

        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $client = $this->client();
        $this->signIn($client, $editor);
        $form = (string) $client->get('/admin/content/page/new?language=en')->getBody();
        self::assertStringContainsString('<optgroup label="Theme patterns"><option value="theme:hero" dir="auto">Hero</option></optgroup>', $form);
        self::assertStringNotContainsString('theme:raw', $form, 'No HTML pattern for an editor');

        $existing = [['type' => 'paragraph', 'attrs' => ['text' => 'Before']]];
        $response = $client->post('/admin/content/page', ['language' => 'en', 'title' => 'Welcome page', 'blocks' => $existing, 'op' => 'pattern:root', 'add_pattern' => ['root' => 'theme:hero']]);
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 2000));
        self::assertStringContainsString('data-focus="block-1"', $html);
        self::assertStringContainsString('name="blocks[0][attrs][text]" rows="4" dir="auto"', $html);
        self::assertMatchesRegularExpression('/name="blocks\[1\]\[attrs\]\[level\]".*<option value="3" selected>/s', $html);
        self::assertStringContainsString('value="Welcome"', $html);
        self::assertStringContainsString('>Intro</textarea>', $html);
        self::assertSame(0, $this->db->table('content_items')->where('title', 'Welcome page')->count(), 'Nothing is saved');

        // An HTML pattern posted by hand is refused for an editor; an unknown one too.
        foreach (['theme:raw', 'theme:nope'] as $id) {
            $refused = $client->post('/admin/content/page', ['language' => 'en', 'title' => 'Welcome page', 'blocks' => $existing, 'op' => 'pattern:root', 'add_pattern' => ['root' => $id]]);
            self::assertSame(422, $refused->getStatusCode(), $id);
            $page = (string) $refused->getBody();
            self::assertStringContainsString('This pattern cannot be inserted here.', $page);
            self::assertStringNotContainsString('name="blocks[1]', $page);
        }
        // A path that names no list is refused.
        $refused = $client->post('/admin/content/page', ['language' => 'en', 'title' => 'Welcome page', 'blocks' => $existing, 'op' => 'pattern:0', 'add_pattern' => ['0' => 'theme:hero']]);
        self::assertSame(422, $refused->getStatusCode());
    }

    /**
     * @return array{type: string, attrs: array{text: string}}
     */
    private static function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'attrs' => ['text' => $text]];
    }

    /**
     * @param array<mixed> $block
     */
    private static function attr(array $block, string $key): mixed
    {
        $attrs = $block['attrs'] ?? null;

        return is_array($attrs) ? ($attrs[$key] ?? null) : null;
    }
}
