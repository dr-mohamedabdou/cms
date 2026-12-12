<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Theme;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Theme templates run in Twig's sandbox: a template that steps outside the allow-list
 * is refused, and the page falls back to the core templates (ADR-029).
 */
#[CoversClass(\Cms\Theme\ThemeSandbox::class)]
final class ThemeSandboxTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->reboot(['logging' => ['driver' => 'file']]);
        $this->actAs(null);
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
        $this->service(ThemeRegistry::class)->forget();
    }

    public function testAnAllowedTemplateRenders(): void
    {
        $html = $this->render('<p class="sandbox-marker">{{ item.title|upper }}</p>{% for i in 1..2 %}{{ i }}{% endfor %}');

        self::assertStringContainsString('<p class="sandbox-marker">ABOUT &lt;US&gt;</p>12', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTemplates(): iterable
    {
        yield 'raw filter' => ['<p class="sandbox-marker">{{ item.title|raw }}</p>'];
        yield 'constant function' => ['<p class="sandbox-marker">{{ constant(\'PHP_VERSION\') }}</p>'];
        yield 'constant test' => ['<p class="sandbox-marker">{{ 1 is constant(\'PHP_INT_SIZE\') ? 1 }}</p>'];
        yield 'source function' => ['<p class="sandbox-marker">{{ source(\'layout.html.twig\') }}</p>'];
        yield 'template from string' => ['<p class="sandbox-marker">{{ include(template_from_string(\'x\')) }}</p>'];
        yield 'autoescape tag' => ['{% autoescape false %}<p class="sandbox-marker">{{ item.title }}</p>{% endautoescape %}'];
        yield 'deprecated tag' => ['{% deprecated \'x\' %}<p class="sandbox-marker"></p>'];
    }

    #[DataProvider('refusedTemplates')]
    public function testARefusedTemplateFallsBackToTheCoreTemplates(string $body): void
    {
        $html = $this->render($body);

        self::assertStringNotContainsString('sandbox-marker', $html, 'The theme template is not used.');
        self::assertStringContainsString('About &lt;us&gt;', $html, 'The core template renders the page instead.');
        self::assertStringNotContainsString('About <us>', $html);
        self::assertStringNotContainsString(PHP_VERSION, $html);
        self::assertStringContainsString('A theme template failed', $this->log(), 'The failure is logged for the site owner.');
    }

    private function render(string $content): string
    {
        ThemeFixtures::write($this->service(Paths::class)->extensions('themes'), 'sandboxed', ['parent' => 'default'], [
            'templates/content.html.twig' => "{% extends 'layout.html.twig' %}{% block content %}" . $content . '{% endblock %}',
        ]);
        $this->service(ThemeRegistry::class)->forget();
        $this->service(ThemeService::class)->activate('sandboxed');
        $this->published($this->page('About <us>', 'en', ['slug' => 'about']));

        $response = $this->client()->get('/about');
        self::assertSame(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function log(): string
    {
        $text = '';
        foreach (glob($this->service(Paths::class)->logs('*')) ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }

        return $text;
    }

    private function published(ContentItem $item): ContentItem
    {
        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
