<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Release;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Testing\Support\TestApplication;
use Cms\Tools\Release\KeyFile;
use Cms\Tools\Release\ReleaseBuilder;
use Cms\Tools\Release\ReleaseVerifier;
use Cms\Update\PackageVerifier;
use Cms\Update\ReleaseKeys;
use Cms\Update\UpdateException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Release packaging (ADR-031): built from this checkout with a stand-in for
 * `composer install`, so no network is needed. CI's upgrade job builds real
 * packages and upgrades a release candidate with them.
 */
#[CoversClass(ReleaseBuilder::class)]
#[CoversClass(ReleaseVerifier::class)]
#[CoversClass(KeyFile::class)]
#[RequiresPhpExtension('zip')]
final class ReleaseBuilderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cms-release-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/out', 0o777, true);
    }

    protected function tearDown(): void
    {
        TestApplication::removeDirectory($this->root);
    }

    public function testAKeyFileIsPrivateAndNeverOverwritten(): void
    {
        $key = KeyFile::generate($this->root . '/release.key', 'cms-test');

        self::assertSame(0o600, fileperms($this->root . '/release.key') & 0o777);
        $read = KeyFile::read($this->root . '/release.key');
        self::assertSame($key->publicKey, $read->publicKey);
        self::assertSame('cms-test', $read->keyId);
        self::assertSame('{"cms-test":"' . base64_encode($key->publicKey) . '"}', $key->publicEntry());

        try {
            KeyFile::generate($this->root . '/release.key', 'cms-test');
            self::fail('An existing key file was overwritten');
        } catch (\RuntimeException) {
            self::assertSame($key->publicKey, KeyFile::read($this->root . '/release.key')->publicKey);
        }

        $data = json_decode((string) file_get_contents($this->root . '/release.key'), true);
        self::assertIsArray($data);
        $data['public_key'] = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        file_put_contents($this->root . '/mismatched.key', json_encode($data));
        $this->expectException(\RuntimeException::class);
        KeyFile::read($this->root . '/mismatched.key');
    }

    public function testInvalidVersionsAreRefused(): void
    {
        $key = KeyFile::generate($this->root . '/release.key', 'cms-test');
        foreach ([['1.0', '0.0.0'], ['1.0.0', '1.0.0'], ['1.0.0-rc.1', '1.0.0'], ["1.0.0\n", '0.0.0']] as [$version, $from]) {
            try {
                $this->builder()->build(dirname(__DIR__, 3), $version, $from, $key, $this->root . '/out', true);
                self::fail('Accepted ' . json_encode([$version, $from]));
            } catch (\InvalidArgumentException) {
                self::assertSame([], glob($this->root . '/out/*') ?: []);
            }
        }
    }

    public function testAFinalVersionWaitsForTheDisclosureAddressAndTheShippedKey(): void
    {
        $key = KeyFile::generate($this->root . '/release.key', 'cms-2027');
        $source = $this->root . '/source';
        mkdir($source . '/docs', 0o777, true);
        mkdir($source . '/resources/security', 0o777, true);
        file_put_contents($source . '/docs/SECURITY.md', "## 14. Reporting vulnerabilities\nSend reports to " . ReleaseBuilder::DISCLOSURE_PLACEHOLDER . ".\n");
        file_put_contents($source . '/resources/security/release-keys.json', '{"keys": {}}');

        $problems = ReleaseBuilder::publicationProblems($source, $key);
        self::assertCount(2, $problems);
        self::assertStringContainsString('disclosure address', $problems[0]);
        self::assertStringContainsString('"cms-2027"', $problems[1]);

        // Another key under the same id is not enough.
        $other = KeyFile::generate($this->root . '/other.key', 'cms-2027');
        file_put_contents($source . '/docs/SECURITY.md', "## 14. Reporting vulnerabilities\nSend reports to security@example.org.\n");
        file_put_contents($source . '/resources/security/release-keys.json', (string) json_encode(['keys' => ['cms-2027' => base64_encode($other->publicKey)]]));
        self::assertCount(1, ReleaseBuilder::publicationProblems($source, $key));

        file_put_contents($source . '/resources/security/release-keys.json', (string) json_encode(['keys' => ['cms-2027' => base64_encode($key->publicKey)]]));
        self::assertSame([], ReleaseBuilder::publicationProblems($source, $key));
    }

    public function testAFinalVersionSignedByAnUnshippedKeyIsRefused(): void
    {
        // A throwaway key is never in the shipped release-keys.json.
        $key = KeyFile::generate($this->root . '/release.key', 'cms-test');
        try {
            $this->builder()->build(dirname(__DIR__, 3), '1.0.0', '0.0.0', $key, $this->root . '/out', true);
            self::fail('A final version was built.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('A final version cannot be built yet', $e->getMessage());
            self::assertSame([], glob($this->root . '/out/*') ?: [], 'Refused before any output');
        }
    }

    public function testAReleaseIsBuiltSignedAndVerified(): void
    {
        $key = KeyFile::generate($this->root . '/release.key', 'cms-test');
        $result = $this->builder()->build(dirname(__DIR__, 3), '0.9.0-rc.1', '0.1.0-dev', $key, $this->root . '/out', true);

        self::assertSame($this->root . '/out/cms-0.9.0-rc.1.zip', $result['install']);
        self::assertSame($this->root . '/out/cms-update-0.9.0-rc.1.zip', $result['update']);
        self::assertSame([], ReleaseVerifier::verify($this->root . '/out', [$key->keyId => $key->publicKey]));

        // The install package: what a host needs, and nothing private or for development.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($result['install']));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $prefix = 'cms-0.9.0-rc.1/';
        foreach (['.htaccess', 'public/index.php', 'public/.htaccess', 'src/.htaccess', 'vendor/.htaccess', 'bin/cms', 'vendor/autoload.php', 'composer.lock', 'config/app.example.php', 'resources/security/release-keys.json', 'docs/INSTALLATION.md', 'storage/.htaccess', 'storage/logs/', 'storage/backups/', 'extensions/plugins/'] as $expected) {
            self::assertContains($prefix . $expected, $names, $expected);
        }
        foreach ($names as $name) {
            self::assertStringStartsWith($prefix, $name);
            self::assertDoesNotMatchRegularExpression('#^cms-[^/]+/(tests|tools|docker|examples|node_modules|\.github|\.git)/#', $name);
            self::assertDoesNotMatchRegularExpression('#^cms-[^/]+/(CLAUDE\.md|config/app\.php|config/security\.php|storage/installed\.lock|phpunit\.xml\.dist|\.gitignore|public/cms-root\.php)$#D', $name);
            self::assertStringNotContainsString('.gitkeep', $name);
        }
        self::assertStringContainsString("public const string CORE = '0.9.0-rc.1';", (string) $zip->getFromName($prefix . 'src/Foundation/Version.php'));
        $stat = $zip->statName($prefix . 'bin/cms');
        self::assertIsArray($stat);
        $os = 0;
        $attributes = 0;
        self::assertTrue($zip->getExternalAttributesName($prefix . 'bin/cms', $os, $attributes));
        self::assertIsInt($attributes);
        self::assertSame(0o755, ($attributes >> 16) & 0o777, 'bin/cms stays executable');
        $zip->close();

        // The update package passes the updater's own checks.
        mkdir($this->root . '/code/resources/security', 0o777, true);
        mkdir($this->root . '/work');
        $verifier = new PackageVerifier(new ReleaseKeys(
            new Paths($this->root . '/code', $this->root . '/site', $this->root . '/site/public'),
            new Config(['security' => ['updates' => ['trusted_keys' => [$key->keyId => base64_encode($key->publicKey)]]]]),
        ));
        $package = $verifier->open($result['update'], $this->root . '/work', '0.1.0');
        self::assertSame('0.9.0-rc.1', $package->manifest->version);
        self::assertSame('0.1.0-dev', $package->manifest->from);
        self::assertContains('src', $package->manifest->directories);
        self::assertContains('vendor', $package->manifest->directories);
        self::assertArrayHasKey('src/Foundation/Version.php', $package->manifest->files);
        self::assertSame([], array_filter(array_keys($package->manifest->files), static fn(string $path): bool => preg_match('#(^|/)\.#', $path) === 1), 'No dotfiles: folders keep their own .htaccess');
        self::assertArrayNotHasKey('public/index.php', $package->manifest->files, 'Only the replaceable folders');
    }

    public function testTamperingOrAnUntrustedKeyIsDetected(): void
    {
        $key = KeyFile::generate($this->root . '/release.key', 'cms-test');
        $result = $this->builder()->build(dirname(__DIR__, 3), '0.9.0', '0.0.0', $key, $this->root . '/out', true, testBuild: true);
        $other = KeyFile::generate($this->root . '/other.key', 'cms-test');

        self::assertSame(['The signature over SHA256SUMS is invalid.'], ReleaseVerifier::verify($this->root . '/out', [$other->keyId => $other->publicKey]));
        self::assertSame(['SHA256SUMS.sig is not signed by a trusted key.'], ReleaseVerifier::verify($this->root . '/out', []));

        file_put_contents($result['install'], 'x', FILE_APPEND);
        self::assertSame(['cms-0.9.0.zip does not match its checksum.'], ReleaseVerifier::verify($this->root . '/out', [$key->keyId => $key->publicKey]));

        file_put_contents($result['sums'], str_replace('cms-0.9.0.zip', 'cms-0.9.1.zip', (string) file_get_contents($result['sums'])));
        self::assertSame(['The signature over SHA256SUMS is invalid.'], ReleaseVerifier::verify($this->root . '/out', [$key->keyId => $key->publicKey]));

        // An update signed by a key the site does not trust is refused by the updater.
        mkdir($this->root . '/code/resources/security', 0o777, true);
        mkdir($this->root . '/work');
        $verifier = new PackageVerifier(new ReleaseKeys(new Paths($this->root . '/code', $this->root . '/site', $this->root . '/site/public'), new Config([])));
        $this->expectException(UpdateException::class);
        $verifier->open($result['update'], $this->root . '/work', '0.1.0');
    }

    private function builder(): ReleaseBuilder
    {
        return new ReleaseBuilder(
            static function (string $staging): void {
                mkdir($staging . '/vendor/composer', 0o755, true);
                file_put_contents($staging . '/vendor/autoload.php', "<?php\n// stand-in for composer install --no-dev\n");
                file_put_contents($staging . '/vendor/composer/installed.json', '{"packages": []}');
            },
            static function (string $message): void {},
        );
    }
}
