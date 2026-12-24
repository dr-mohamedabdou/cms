<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Marketplace;

use Cms\Extension\ExtensionException;
use Cms\Extension\Marketplace\IndexSignature;
use Cms\Extension\Marketplace\IndexWriter;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryService;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Testing\Support\TestApplication;
use Cms\Testing\Support\TestServicesProvider;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\FakeRegistryTransport;
use Cms\Tests\Support\MarketplaceTestProvider;
use Cms\Tools\Marketplace\PackageReviewer;
use Cms\Tools\Marketplace\PackageSigner;
use Cms\Tools\Marketplace\RegistryWorkspace;
use Cms\Tools\Release\KeyFile;

/**
 * A registry built with the real operator tools (tools/marketplace) and
 * throwaway keys, and a site configured to trust it (ADR-044).
 */
abstract class MarketplaceTestCase extends ExtensionTestCase
{
    protected const string SAMPLE = __DIR__ . '/../../../../examples/plugins/sample-notes';
    protected const string REGISTRY = 'test';

    protected string $scratch;
    protected string $registryDir;
    protected KeyFile $vendorKey;
    protected KeyFile $registryKey;
    protected RegistryWorkspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = sys_get_temp_dir() . '/cms-marketplace-' . bin2hex(random_bytes(6));
        mkdir($this->scratch . '/keys', 0o700, true);
        $this->registryDir = $this->scratch . '/registry';
        $this->vendorKey = KeyFile::generate($this->scratch . '/keys/vendor.key', 'acme-1');
        $this->registryKey = KeyFile::generate($this->scratch . '/keys/registry.key', 'test-registry');
        $this->workspace = RegistryWorkspace::init($this->registryDir, self::REGISTRY, $this->now());
        $this->workspace->addVendor('acme-1', 'Acme', base64_encode($this->vendorKey->publicKey));
    }

    protected function tearDown(): void
    {
        TestApplication::removeDirectory($this->scratch);
        parent::tearDown();
    }

    protected function now(): \DateTimeImmutable
    {
        return $this->app->make(FrozenClock::class)->now();
    }

    /**
     * Boots the site trusting the test registry, read from disk or (remote) through FakeRegistryTransport.
     *
     * @param array<string, mixed> $extra more security.extensions settings
     */
    protected function trust(string $mode = 'signed_only', bool $remote = false, array $extra = [], ?string $publicKey = null): void
    {
        $location = $remote ? FakeRegistryTransport::BASE . 'index.json' : $this->registryDir . '/index.json';
        $security = is_array($this->appConfig['security'] ?? null) ? $this->appConfig['security'] : [];
        $extensions = is_array($security['extensions'] ?? null) ? $security['extensions'] : [];
        $security['extensions'] = array_replace($extensions, $extra, ['install_mode' => $mode, 'registries' => [
            self::REGISTRY => ['index' => $location, 'public_key' => $publicKey ?? base64_encode($this->registryKey->publicKey)],
        ]]);
        $this->appConfig['security'] = $security;
        $clock = $this->now();
        $this->app = TestApplication::create($this->appConfig, dirname($this->app->paths->storage()), [TestServicesProvider::class, MarketplaceTestProvider::class]);
        $this->app->make(FrozenClock::class)->set($clock);
        $this->transport()->root = $this->registryDir;
        $this->actAs(null);
    }

    protected function transport(): FakeRegistryTransport
    {
        return $this->app->make(FakeRegistryTransport::class);
    }

    /**
     * Signs, reviews and adds a version of the sample plugin under $slug.
     *
     * @param array<string, mixed> $manifest keys to replace in plugin.json
     * @param ?callable(string): void $alter changes the plugin's folder before signing
     *
     * @return string the package zip
     */
    protected function publish(string $version, array $manifest = [], ?callable $alter = null, string $slug = 'sample-notes', ?KeyFile $key = null): string
    {
        $directory = $this->scratch . '/src/' . $slug . '-' . $version . '/' . $slug;
        self::copyTree(self::SAMPLE, $directory);
        $data = json_decode((string) file_get_contents($directory . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        file_put_contents($directory . '/plugin.json', json_encode(array_replace($data, ['slug' => $slug, 'version' => $version], $manifest), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($alter !== null) {
            $alter($directory);
        }
        $zip = $this->scratch . '/' . $slug . '-' . $version . '.zip';
        PackageSigner::sign($directory, 'plugin', $key ?? $this->vendorKey, $zip);
        $report = PackageReviewer::review($zip, null, [], $this->now());
        $reportFile = $this->scratch . '/' . $slug . '-' . $version . '.review.json';
        file_put_contents($reportFile, $report->toJson());
        $this->workspace->addVersion($zip, $reportFile, $this->now());

        return $zip;
    }

    /**
     * Signs, reviews and adds a version of a small theme.
     */
    protected function publishTheme(string $slug, string $version): string
    {
        $directory = \Cms\Tests\Support\ThemeFixtures::write($this->scratch . '/themes/' . $version, $slug, ['version' => $version], ['templates/home.html.twig' => '<p>Home ' . $version . '</p>']);
        $zip = $this->scratch . '/' . $slug . '-' . $version . '.zip';
        PackageSigner::sign($directory, 'theme', $this->vendorKey, $zip);
        $reportFile = $this->scratch . '/' . $slug . '-' . $version . '.review.json';
        file_put_contents($reportFile, PackageReviewer::review($zip, null, [], $this->now())->toJson());
        $this->workspace->addVersion($zip, $reportFile, $this->now());

        return $zip;
    }

    protected function build(): RegistryIndex
    {
        return $this->workspace->build($this->registryKey, $this->now());
    }

    /**
     * Rewrites the last index with $change, one serial higher, and signs it with the registry key.
     *
     * @param callable(RegistryIndex): RegistryIndex $change
     */
    protected function resign(callable $change): void
    {
        $current = $this->currentIndex();
        $changed = $change($current);
        $json = IndexWriter::json(new RegistryIndex($changed->registry, $current->serial + 1, $changed->builtAt, $changed->vendors, $changed->packages));
        file_put_contents($this->registryDir . '/index.json', $json);
        file_put_contents($this->registryDir . '/index.json.sig', IndexSignature::create(self::REGISTRY, $json, $this->registryKey->secretKey));
    }

    protected function currentIndex(): RegistryIndex
    {
        return \Cms\Extension\Marketplace\IndexParser::parse((string) file_get_contents($this->registryDir . '/index.json'), self::REGISTRY);
    }

    protected function refresh(): RegistryIndex
    {
        $result = $this->registries()->refresh(self::REGISTRY)[self::REGISTRY] ?? null;
        if ($result instanceof ExtensionException) {
            throw $result;
        }
        self::assertInstanceOf(RegistryIndex::class, $result);

        return $result;
    }

    protected function registries(): RegistryService
    {
        return $this->app->make(RegistryService::class);
    }

    protected function expectRefusal(string $key, callable $step, string $message = ''): ExtensionException
    {
        try {
            $step();
        } catch (ExtensionException $e) {
            self::assertSame($key, $e->key, $e->getMessage() . ' ' . json_encode($e->params) . ' ' . $message);

            return $e;
        }
        self::fail('Expected ' . $key . ' ' . $message);
    }

    protected static function copyTree(string $source, string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0o777, true);
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $destination = $target . '/' . substr($file->getPathname(), strlen($source) + 1);
                $file->isDir() ? @mkdir($destination) : copy($file->getPathname(), $destination);
            }
        }
    }
}
