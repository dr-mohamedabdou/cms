<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Tools;

use Cms\Tools\Marketplace\PackageReviewer;
use Cms\Tools\Marketplace\PackageZip;
use Cms\Tools\Marketplace\ReviewReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The registry review tool (ADR-044): the snippet corpus in
 * tests/Fixtures/marketplace/review-corpus.json, whole packages, and the
 * first-party modules, which must pass with no findings.
 */
#[CoversClass(PackageReviewer::class)]
#[CoversClass(ReviewReport::class)]
final class PackageReviewerTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private string $scratch;

    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir() . '/cms-review-test-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->scratch));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>, list<string>}>
     */
    public static function corpus(): iterable
    {
        $data = json_decode((string) file_get_contents(self::ROOT . '/tests/Fixtures/marketplace/review-corpus.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['cases']);
        foreach ($data['cases'] as $case) {
            self::assertIsArray($case);
            self::assertIsString($case['name']);
            self::assertIsString($case['code']);
            yield $case['name'] => [$case['code'], self::strings($case['rules'] ?? []), self::strings($case['hosts'] ?? []), self::strings($case['used'] ?? [])];
        }
    }

    /**
     * @param list<string> $rules
     * @param list<string> $hosts
     * @param list<string> $used
     */
    #[DataProvider('corpus')]
    public function testTheCorpus(string $code, array $rules, array $hosts, array $used): void
    {
        $foundHosts = [];
        $foundUsed = [];
        $findings = PackageReviewer::scan($code, 'src/Case.php', $foundHosts, $foundUsed);
        $found = array_values(array_unique(array_map(static fn(array $f): string => $f['rule'], $findings)));
        sort($found);
        sort($rules);
        self::assertSame($rules, $found);
        self::assertSame($hosts, array_keys($foundHosts));
        self::assertSame($used, array_keys($foundUsed));
    }

    public function testACleanPackagePassesAndTheReportRoundTrips(): void
    {
        $report = $this->review($this->plugin('clean', ['database'], ['src/Plugin.php' => "<?php\nnamespace Clean;\nfinal class Plugin { public function boot(\\Cms\\Extension\\Api\\PluginContext \$c): void { \$c->database(); } }\n"]));

        self::assertTrue($report->passed(), json_encode($report->findings, JSON_THROW_ON_ERROR));
        self::assertSame(['database'], $report->used);
        $copy = ReviewReport::fromJson($report->toJson());
        self::assertEquals($report, $copy);
        self::assertStringContainsString('No findings.', PackageReviewer::markdown($report));
    }

    public function testPackageLevelFindings(): void
    {
        $report = $this->review($this->plugin('bad', [], [
            'src/Plugin.php' => "<?php\nnamespace Bad;\nfinal class Plugin { public function boot(\\Cms\\Extension\\Api\\PluginContext \$c): void { \$c->mailer(); new \\Cms\\Database\\Connection(); } }\n",
            'src/Broken.php' => "<?php\nfunction (\n",
            'shell.phtml' => '<?php system($_GET["c"]);',
            'assets/run.sh' => 'rm -rf /',
            'tests/PluginTest.php' => "<?php\nnamespace Bad\\Tests;\nuse Cms\\Database\\Connection;\n",

        ]));

        $rules = array_map(static fn(array $f): string => $f['rule'] . ' ' . $f['file'], $report->findings);
        self::assertContains('capability_undeclared plugin.json', $rules);
        self::assertContains('forbidden_api src/Plugin.php', $rules);
        self::assertNotContains('forbidden_api tests/PluginTest.php', $rules, 'A plugin\'s tests are never loaded by a site.');
        self::assertContains('php_syntax src/Broken.php', $rules);
        self::assertContains('file_type shell.phtml', $rules);
        self::assertContains('file_type assets/run.sh', $rules);
        self::assertFalse($report->passed());
        self::assertStringContainsString('**no**', PackageReviewer::markdown($report));
    }

    public function testAnArchiveASiteWouldRefuseIsNotReviewed(): void
    {
        $zip = $this->plugin('dotfile', [], ['public/.htaccess' => 'Options +ExecCGI']);

        $this->expectException(\Cms\Extension\ExtensionException::class);
        $this->review($zip);
    }

    public function testAcceptedFindingsPassWithTheirReasonAndNewCapabilitiesAreCalledOut(): void
    {
        $previous = $this->plugin('grow', [], ['src/Plugin.php' => "<?php\nnamespace Grow;\nfinal class Plugin {}\n"], '1.0.0');
        $next = $this->plugin('grow', ['mail.send'], ['src/Plugin.php' => "<?php\nnamespace Grow;\nfinal class Plugin { public function boot(\\Cms\\Extension\\Api\\PluginContext \$c): void { \$c->mailer(); \$x = base64_decode('eA=='); } }\n"], '1.1.0');

        $report = PackageReviewer::review($next, $previous, [], new \DateTimeImmutable('2026-12-24 10:00:00'));
        $rules = array_column($report->findings, 'rule');
        self::assertContains('capability_added', $rules);
        self::assertContains('decoding', $rules);
        self::assertFalse($report->passed());

        $accepted = PackageReviewer::review($next, $previous, [
            ['rule' => 'capability_added', 'file' => 'plugin.json', 'reason' => 'Sends the weekly digest.'],
            ['rule' => 'decoding', 'file' => 'src/Plugin.php', 'reason' => 'Decodes a fixed constant.'],
        ], new \DateTimeImmutable('2026-12-24 10:00:00'));
        self::assertTrue($accepted->passed());
        self::assertSame(2, $accepted->accepted());
        self::assertContains('mail.send', $accepted->declared);
        self::assertNotContains('mail.send', $accepted->previous ?? []);
    }

    public function testTheFirstPartyModulesPassWithNoFindings(): void
    {
        $modules = glob(self::ROOT . '/extensions/plugins/*', GLOB_ONLYDIR) ?: [];
        if ($modules === []) {
            // CI's core-only job removes the modules.
            self::markTestSkipped('The first-party modules are not in this checkout.');
        }
        foreach ($modules as $directory) {
            $zip = $this->scratch . '/' . basename($directory) . '.zip';
            PackageZip::create($directory, basename($directory), $zip);
            $report = PackageReviewer::review($zip, null, [], new \DateTimeImmutable('2026-12-24 10:00:00'));
            $blocking = array_filter($report->findings, static fn(array $f): bool => $f['severity'] !== 'info');
            self::assertSame([], array_values($blocking), basename($directory));
        }
    }

    /**
     * @param list<string> $capabilities
     * @param array<string, string> $files
     */
    private function plugin(string $slug, array $capabilities, array $files, string $version = '1.0.0'): string
    {
        $directory = $this->scratch . '/' . $slug . '-' . $version . '/' . $slug;
        mkdir($directory, 0o777, true);
        $ns = ucfirst($slug);
        file_put_contents($directory . '/plugin.json', json_encode(['slug' => $slug, 'name' => ['en' => $ns], 'version' => $version, 'autoload' => ['psr-4' => [$ns . '\\' => 'src/']], 'entry' => $ns . '\\Plugin', 'permissions' => $capabilities], JSON_THROW_ON_ERROR));
        foreach ($files as $path => $content) {
            @mkdir(dirname($directory . '/' . $path), 0o777, true);
            file_put_contents($directory . '/' . $path, $content);
        }
        $zip = $this->scratch . '/' . $slug . '-' . $version . '.zip';
        PackageZip::create($directory, $slug, $zip);

        return $zip;
    }

    private function review(string $zip): ReviewReport
    {
        return PackageReviewer::review($zip, null, [], new \DateTimeImmutable('2026-12-24 10:00:00'));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(static fn(mixed $v): string => is_string($v) ? $v : '', $value));
    }
}
