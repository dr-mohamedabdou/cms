<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Update;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Testing\Support\TestApplication;
use Cms\Tests\Support\UpdatePackageBuilder;
use Cms\Update\PackageVerifier;
use Cms\Update\ReleaseKeys;
use Cms\Update\UpdateException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Nothing in a core update package is trusted before its signature, version
 * and every file are checked (ADR-030).
 */
#[RequiresPhpExtension('zip')]
final class PackageVerifierTest extends TestCase
{
    private string $root;
    /** @var array{secret: string, public: string} */
    private array $key;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cms-verify-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/code/resources/security', 0o777, true);
        mkdir($this->root . '/work', 0o777, true);
        $this->key = UpdatePackageBuilder::keyPair();
    }

    protected function tearDown(): void
    {
        TestApplication::removeDirectory($this->root);
    }

    public function testAValidPackage(): void
    {
        $package = $this->verifier()->open($this->build(), $this->work(), '0.1.0');

        self::assertSame('0.2.0', $package->manifest->version);
        self::assertSame(['src', 'database'], $package->manifest->directories);
        self::assertSame(UpdatePackageBuilder::KEY_ID, $package->keyId);
        self::assertSame(64, strlen($package->checksum));
        self::assertStringEqualsFile($package->directory('src') . '/Foundation/Version.php', '<?php // 0.2.0');
    }

    public function testKeysFromTheBundledFileAreTrusted(): void
    {
        file_put_contents($this->root . '/code/resources/security/release-keys.json', json_encode(['keys' => ['vendor-2027' => $this->key['public']]]));

        $package = $this->verifier([])->open($this->build(keyId: 'vendor-2027'), $this->work(), '0.1.0');
        self::assertSame('vendor-2027', $package->keyId);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        yield 'unsigned' => ['updates.error.unsigned', ['signed' => false]];
        yield 'unknown key id' => ['updates.error.untrusted_key', ['keyId' => 'someone-else']];
        yield 'signed by another key' => ['updates.error.signature', ['otherKey' => true]];
        yield 'manifest changed after signing' => ['updates.error.signature', ['afterSigning' => true]];
        yield 'file changed' => ['updates.error.file_hash', ['manifest' => ['files' => ['src/Foundation/Version.php' => str_repeat('0', 64), 'database/migrations/README' => hash('sha256', 'none')]]]];
        yield 'file missing' => ['updates.error.file_missing', ['manifest' => ['files' => ['src/Foundation/Version.php' => hash('sha256', '<?php // 0.2.0'), 'src/Missing.php' => hash('sha256', 'x'), 'database/migrations/README' => hash('sha256', 'none')]]]];
        yield 'unlisted file' => ['updates.error.file_unlisted', ['extra' => ['files/src/Backdoor.php' => '<?php system($_GET["c"]);']]];
        yield 'unlisted file at the root' => ['updates.error.file_unlisted', ['extra' => ['install.php' => '<?php']]];
        yield 'directory not allowed' => ['updates.error.directory', ['manifest' => ['directories' => ['src', 'config']]]];
        yield 'public front controller' => ['updates.error.directory', ['manifest' => ['directories' => ['public']]]];
        yield 'path escaping its directory' => ['updates.error.manifest', ['manifest' => ['files' => ['src/../config/app.php' => str_repeat('0', 64)]]]];
        yield 'not a core package' => ['updates.error.manifest', ['manifest' => ['component' => 'plugin:notes']]];
        yield 'unknown format' => ['updates.error.manifest', ['manifest' => ['format' => 2]]];
        yield 'same version' => ['updates.error.not_newer', ['version' => '0.1.0']];
        yield 'older version' => ['updates.error.not_newer', ['version' => '0.0.9']];
        yield 'from a newer version' => ['updates.error.too_old', ['from' => '0.1.5']];
        yield 'needs a newer PHP' => ['updates.error.php', ['manifest' => ['requires' => ['php' => '99.0', 'from' => '0.1.0']]]];
        yield 'hidden file in the archive' => ['updates.error.archive', ['extra' => ['files/src/.htaccess' => 'x']]];
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('refusals')]
    public function testRefusals(string $key, array $case): void
    {
        $version = is_string($case['version'] ?? null) ? $case['version'] : '0.2.0';
        $from = is_string($case['from'] ?? null) ? $case['from'] : '0.1.0';
        $secret = ($case['otherKey'] ?? false) === true ? UpdatePackageBuilder::keyPair()['secret'] : $this->key['secret'];
        $manifest = [];
        foreach (is_array($case['manifest'] ?? null) ? $case['manifest'] : [] as $field => $value) {
            $manifest[(string) $field] = $value;
        }
        $extra = [];
        foreach (is_array($case['extra'] ?? null) ? $case['extra'] : [] as $path => $contents) {
            $extra[(string) $path] = is_string($contents) ? $contents : '';
        }
        $zip = UpdatePackageBuilder::build(
            $this->root . '/package.zip',
            $version,
            $from,
            ['src', 'database'],
            self::files($version),
            $secret,
            is_string($case['keyId'] ?? null) ? $case['keyId'] : UpdatePackageBuilder::KEY_ID,
            $manifest,
            ($case['afterSigning'] ?? false) === true ? static fn(string $json): string => str_replace('"0.2.0"', '"9.9.9"', $json) : null,
            $extra,
            ($case['signed'] ?? true) === true,
        );

        try {
            $this->verifier()->open($zip, $this->work(), '0.1.0');
            self::fail('The package must be refused.');
        } catch (UpdateException $e) {
            self::assertSame($key, $e->key, $e->getMessage());
        }
    }

    public function testRevokedKeysAreRefusedByIdAndByPublicKey(): void
    {
        file_put_contents($this->root . '/code/resources/security/revoked-keys.json', json_encode(['revoked' => [UpdatePackageBuilder::KEY_ID]]));
        try {
            $this->verifier()->open($this->build(), $this->work(), '0.1.0');
            self::fail('A revoked key id must be refused.');
        } catch (UpdateException $e) {
            self::assertSame('updates.error.revoked_key', $e->key);
        }

        file_put_contents($this->root . '/code/resources/security/revoked-keys.json', json_encode(['revoked' => [$this->key['public']]]));
        try {
            $this->verifier()->open($this->build(), $this->work(), '0.1.0');
            self::fail('A revoked public key must be refused under any id.');
        } catch (UpdateException $e) {
            self::assertSame('updates.error.untrusted_key', $e->key);
        }
    }

    private function build(string $keyId = UpdatePackageBuilder::KEY_ID): string
    {
        return UpdatePackageBuilder::build($this->root . '/package.zip', '0.2.0', '0.1.0', ['src', 'database'], self::files('0.2.0'), $this->key['secret'], $keyId);
    }

    /**
     * @return array<string, string>
     */
    private static function files(string $version): array
    {
        return ['src/Foundation/Version.php' => '<?php // ' . $version, 'database/migrations/README' => 'none'];
    }

    /**
     * @param array<string, string>|null $trusted
     */
    private function verifier(?array $trusted = null): PackageVerifier
    {
        $paths = new Paths($this->root . '/code', $this->root . '/site', $this->root . '/site/public');
        $config = new Config(['security' => ['updates' => ['trusted_keys' => $trusted ?? [UpdatePackageBuilder::KEY_ID => $this->key['public']]]]]);

        return new PackageVerifier(new ReleaseKeys($paths, $config));
    }

    private function work(): string
    {
        $work = $this->root . '/work/' . bin2hex(random_bytes(4));
        mkdir($work, 0o777, true);

        return $work;
    }
}
