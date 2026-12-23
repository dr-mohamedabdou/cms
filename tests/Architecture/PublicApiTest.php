<?php

declare(strict_types=1);

namespace Cms\Tests\Architecture;

use Cms\Sdk\Reference\ApiSnapshot;
use Cms\Sdk\Reference\PublicApi;
use Cms\Sdk\Reference\ReferenceSite;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The public API guard (ADR-037): the public symbols of Cms\Contracts,
 * Cms\Extension\Api and Cms\Testing match the recorded snapshot, and each
 * has a docblock summary for the reference.
 */
#[CoversClass(ApiSnapshot::class)]
#[CoversClass(PublicApi::class)]
#[CoversClass(ReferenceSite::class)]
final class PublicApiTest extends TestCase
{
    private const string SNAPSHOT = __DIR__ . '/../Fixtures/sdk/public-api.txt';

    public function testThePublicApiMatchesItsSnapshot(): void
    {
        self::assertFileExists(self::SNAPSHOT);
        self::assertSame(
            (string) file_get_contents(self::SNAPSHOT),
            $this->snapshot()->render(),
            'The public API changed. If that is intended, run php tools/sdk/api-snapshot.php, commit the new snapshot and record the change in CHANGELOG.md (a removed or changed signature is a breaking change).',
        );
    }

    public function testEveryPublicSymbolIsDocumented(): void
    {
        self::assertSame([], $this->snapshot()->undocumented(), 'Give each of these a docblock summary.');
    }

    public function testInternalClassesAndPrivateMembersAreLeftOut(): void
    {
        $text = $this->snapshot()->render();
        self::assertStringContainsString("interface Cms\\Extension\\Api\\PluginInterface\n", $text);
        self::assertStringContainsString('abstract class Cms\\Testing\\PluginTestCase extends PHPUnit\\Framework\\TestCase', $text);
        self::assertStringContainsString('    protected function assertPluginContract(): void', $text, 'A class a plugin extends shows its protected methods.');
        self::assertStringNotContainsString('Cms\\Testing\\Support\\', $text, '@internal classes are not public API.');
        self::assertDoesNotMatchRegularExpression('/^\s+private /m', $text, 'Private methods are left out.');
    }

    public function testASignatureChangeShowsInTheSnapshot(): void
    {
        $class = new \ReflectionClass(\Cms\Extension\Api\Database\Query::class);
        self::assertSame('public function where(string $column, mixed $operatorOrValue, mixed $value = null): self', PublicApi::method($class->getMethod('where')));
        self::assertSame('interface Cms\\Extension\\Api\\Database\\Query', PublicApi::declaration($class));
        self::assertSame("[0 => 'a', 'b' => [1, null]]", PublicApi::value(['a', 'b' => [1, null]]));
        self::assertSame("['a', 'b']", PublicApi::value(['a', 'b']));
        self::assertSame('Summary on two lines.', PublicApi::summary("/**\n * Summary on\n * two lines.\n *\n * More.\n * @param int \$x\n */"));
        self::assertSame('', PublicApi::summary("/**\n * @api\n */"));
    }

    public function testTheReferenceSiteBuildsWithWorkingLinksAndNoScripts(): void
    {
        $directory = sys_get_temp_dir() . '/cms-api-reference-' . bin2hex(random_bytes(4));
        try {
            $api = new PublicApi(dirname(__DIR__, 2));
            $files = (new ReferenceSite($api))->build($directory);
            foreach ($api->classes() as $class) {
                self::assertContains(ReferenceSite::file($class->getName()), $files);
            }
            foreach (['index.html', 'capabilities.html', 'events.html', 'filters.html', 'hooks.html', 'style.css'] as $page) {
                self::assertContains($page, $files);
            }
            foreach ($files as $file) {
                if (!str_ends_with($file, '.html')) {
                    continue;
                }
                $html = (string) file_get_contents($directory . '/' . $file);
                self::assertStringNotContainsStringIgnoringCase('<script', $html, $file);
                self::assertStringContainsString('<a class="skip" href="#main">', $html, $file);
                self::assertStringContainsString('<main id="main">', $html, $file);
                self::assertSame(1, substr_count($html, '<h1'), $file);
                preg_match_all('/href="([^"#]+)/', $html, $links);
                foreach ($links[1] as $link) {
                    self::assertFileExists($directory . '/' . $link, $file . ' links to a missing page');
                }
            }
            $capabilities = (string) file_get_contents($directory . '/capabilities.html');
            foreach (\Cms\Extension\Api\Capability::AVAILABLE as $capability) {
                self::assertStringContainsString('<td><code>' . $capability . '</code></td>', $capabilities);
            }
            self::assertStringContainsString('content.item.transition_held', (string) file_get_contents($directory . '/events.html'));
            self::assertStringContainsString('<a href="Cms.Extension.Api.PluginAudit.html">', (string) file_get_contents($directory . '/Cms.Extension.Api.PluginContext.html'), 'Types link to their pages.');
        } finally {
            array_map('unlink', glob($directory . '/*') ?: []);
            @rmdir($directory);
        }
    }

    private function snapshot(): ApiSnapshot
    {
        return new ApiSnapshot(new PublicApi(dirname(__DIR__, 2)));
    }
}
