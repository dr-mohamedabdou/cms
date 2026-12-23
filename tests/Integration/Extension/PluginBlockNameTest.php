<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Block\BlockRenderer;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Extension\ExtensionRecord;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Regression (Phase 18): a plugin block named outside "{slug}/…" used to
 * throw while the block registry was built, so one plugin could stop every
 * page from rendering. The plugin now fails alone.
 */
#[CoversNothing]
final class PluginBlockNameTest extends ExtensionTestCase
{
    public function testAPluginWhoseBlockTakesACoreNameFailsAloneAndTheSiteKeepsWorking(): void
    {
        $this->placePlugin(self::FIXTURES . '/misnamed-block');
        $this->plugins()->install('misnamed-block');
        $this->plugins()->activate('misnamed-block');
        $this->next();
        $this->app->boot();

        $registry = $this->service(BlockTypeRegistry::class);
        self::assertTrue($registry->has('paragraph'));
        self::assertNotInstanceOf(\Fixture\MisnamedBlock\ParagraphImpostor::class, $registry->get('paragraph'), 'The core paragraph is kept.');
        self::assertSame(ExtensionRecord::FAILED, $this->record('misnamed-block')?->status);

        $html = $this->service(BlockRenderer::class)->render([['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'It renders.'], 'children' => []]], 'en');
        self::assertStringContainsString('It renders.', $html);
    }
}
