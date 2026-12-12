<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Workflow\WorkflowService;
use Cms\Foundation\Paths;
use Cms\Http\Routing\Router;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Theme\ThemeRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

/**
 * The core on its own (ADR-029 exit criterion): no theme, plugin or starter
 * pack is installed, and the site and its administration still work. CI runs
 * this group with the bundled extensions and examples deleted.
 */
#[CoversNothing]
#[Group('core-only')]
final class CoreOnlyTest extends ContentTestCase
{
    public function testTheSiteRunsWithoutAnyExtension(): void
    {
        $extensions = $this->service(Paths::class)->extensions();
        self::assertSame([], glob($extensions . '/*/*') ?: [], 'No theme, plugin or pack is installed.');
        self::assertNull($this->service(ThemeRegistry::class)->active(), 'No theme is available.');

        $this->actAs(null);
        $page = $this->page('Welcome', 'en', ['slug' => 'welcome', 'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Core only.']]]]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');

        $response = $this->client()->get('/welcome');
        self::assertSame(200, $response->getStatusCode(), 'The built-in templates render the page.');
        self::assertStringContainsString('Core only.', (string) $response->getBody());
        self::assertSame(200, $this->client()->get('/sitemap.xml')->getStatusCode());
        self::assertSame(200, $this->client()->get('/robots.txt')->getStatusCode());

        $owner = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $owner);
        foreach (['/admin', '/admin/themes', '/admin/extensions', '/admin/content/page'] as $path) {
            self::assertSame(200, $client->get($path)->getStatusCode(), $path);
        }
        self::assertStringContainsString('No plugins were found', (string) $client->get('/admin/extensions')->getBody());

        foreach ($this->service(Router::class)->routes() as $route) {
            self::assertStringNotContainsString('/ext/', $route->path, 'No extension routes are registered.');
        }
    }
}
