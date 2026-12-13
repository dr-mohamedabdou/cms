<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Pattern\BlockPattern;
use Cms\Content\Pattern\PatternLibrary;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\Registration;

/**
 * Plugin block patterns (ADR-032): the registrar's pattern(), which needs
 * the "blocks" capability, and the patterns an active plugin offers.
 */
final class PluginPatternTest extends ExtensionTestCase
{
    public function testAnActivePluginsPatternsAreOfferedAndChecked(): void
    {
        $this->placePlugin(self::FIXTURES . '/patterned');
        $this->plugins()->install('patterned');
        $this->plugins()->activate('patterned');
        $this->next();
        $this->app->boot();

        $library = $this->service(PatternLibrary::class);
        $english = $library->all('en');
        self::assertSame(['plugin:patterned.callout', 'plugin:patterned.greeting'], array_map(static fn(BlockPattern $p): string => $p->id, $english), 'The invalid pattern is left out');
        self::assertSame('Callout', $english[0]->title);
        self::assertSame('quote', $english[0]->blocks[0]['type'] ?? null);
        self::assertSame('Hello', self::attr($english[1]->blocks[0], 'text'));

        $arabic = $library->all('ar');
        self::assertSame('تنبيه', $arabic[0]->title);
        self::assertSame('Greeting', $arabic[1]->title, 'Falls back to the English title');
        self::assertSame('مرحبًا', self::attr($arabic[1]->blocks[0], 'text'));

        $this->plugins()->deactivate('patterned');
        $this->next();
        $this->app->boot();
        self::assertSame([], $this->service(PatternLibrary::class)->all('en'), 'An inactive plugin offers nothing');
    }

    public function testTheCapabilityIsRequiredAndPatternsAreChecked(): void
    {
        try {
            (new Registration('patterned', []))->pattern('callout', ['en' => 'Callout'], [['type' => 'paragraph']]);
            self::fail('A pattern was registered without the blocks capability.');
        } catch (CapabilityNotGrantedException) {
        }

        $with = new Registration('patterned', ['blocks']);
        $bad = [
            ['Bad Key', ['en' => 'A'], [['type' => 'paragraph']]],
            ['callout', [], [['type' => 'paragraph']]],
            ['callout', ['en' => ' '], [['type' => 'paragraph']]],
            ['callout', ['en' => str_repeat('a', 201)], [['type' => 'paragraph']]],
            ['callout', ['en' => 'A'], []],
            ['callout', ['en' => 'A'], [['type' => 'paragraph', 'attrs' => ['text' => str_repeat('a', 270_000)]]]],
        ];
        foreach ($bad as [$key, $title, $blocks]) {
            try {
                $with->pattern($key, $title, $blocks);
                self::fail(sprintf('Accepted pattern "%s".', $key));
            } catch (\InvalidArgumentException) {
            }
        }
        $with->pattern('callout', ['en' => 'Callout'], [['type' => 'paragraph']]);
        $this->expectException(\InvalidArgumentException::class);
        $with->pattern('callout', ['en' => 'Again'], [['type' => 'paragraph']]);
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
