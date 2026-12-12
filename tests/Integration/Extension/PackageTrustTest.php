<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Extension\ExtensionException;
use Cms\Extension\Integrity\IntegrityChecker;
use Cms\Extension\Package\PackageChecksum;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Install policy, package signatures and the integrity check (ADR-029, SECURITY.md §8).
 */
#[CoversNothing]
final class PackageTrustTest extends ExtensionTestCase
{
    public function testTheDisabledPolicyRefusesEverything(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->rebootWith(['security' => ['extensions' => ['install_mode' => 'disabled']]]);

        $this->expectRefusal('extensions.error.policy_disabled', fn() => $this->plugins()->install('sample-notes'));
    }

    public function testAnUnknownPolicyValueIsTreatedAsDisabled(): void
    {
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->rebootWith(['security' => ['extensions' => ['install_mode' => 'everything']]]);

        $this->expectRefusal('extensions.error.policy_disabled', fn() => $this->plugins()->install('sample-notes'));
    }

    public function testAValidSignatureFromATrustedKeyIsRecorded(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $directory = $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->sign($directory, 'test-key', sodium_crypto_sign_secretkey($keys));
        $this->rebootWith(['security' => ['extensions' => ['trusted_keys' => ['test-key' => base64_encode(sodium_crypto_sign_publickey($keys))]]]]);

        $record = $this->plugins()->install('sample-notes');
        self::assertSame('verified', $record->signatureStatus);
        self::assertSame('test-key', $record->signatureKeyId);
    }

    public function testInvalidSignaturesAreAlwaysRefused(): void
    {
        $trusted = sodium_crypto_sign_keypair();
        $other = sodium_crypto_sign_keypair();
        $directory = $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->rebootWith(['security' => ['extensions' => ['trusted_keys' => ['test-key' => base64_encode(sodium_crypto_sign_publickey($trusted))]]]]);

        // Signed by a key that is not trusted.
        $this->sign($directory, 'other-key', sodium_crypto_sign_secretkey($other));
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->plugins()->install('sample-notes'));

        // Signed with the wrong key under a trusted id.
        $this->sign($directory, 'test-key', sodium_crypto_sign_secretkey($other));
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->plugins()->install('sample-notes'));

        // Signed correctly, then a file was changed.
        $this->sign($directory, 'test-key', sodium_crypto_sign_secretkey($trusted));
        file_put_contents($directory . '/src/Backdoor.php', "<?php\n");
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->plugins()->install('sample-notes'));

        file_put_contents($directory . '/signature.json', '{not json');
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->plugins()->install('sample-notes'));
    }

    public function testModifiedFilesAreReportedAndBlockActivation(): void
    {
        $directory = $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        $checker = $this->service(IntegrityChecker::class);
        self::assertSame([['type' => 'plugin', 'slug' => 'sample-notes', 'version' => '1.0.0', 'status' => 'ok']], $checker->checkExtensions());

        file_put_contents($directory . '/src/Plugin.php', "\n// changed\n", FILE_APPEND);
        self::assertSame('modified', $checker->checkExtensions()[0]['status']);
        $this->expectRefusal('extensions.error.modified', fn() => $this->plugins()->activate('sample-notes'));

        $this->placePlugin(self::FIXTURES . '/broken-boot');
        symlink('/etc/hostname', $this->service(\Cms\Foundation\Paths::class)->extensions('plugins/broken-boot/link'));
        $this->expectRefusal('extensions.error.package_links', fn() => $this->plugins()->install('broken-boot'));
    }

    public function testTheCoreManifestDetectsChanges(): void
    {
        $checker = $this->service(IntegrityChecker::class);
        $manifest = $checker->manifestPath();
        $existing = is_file($manifest) ? file_get_contents($manifest) : null;
        try {
            if ($existing === null) {
                self::assertFalse($checker->checkCore()['manifest'], 'A development checkout has no release manifest.');
            }
            self::assertGreaterThan(100, $checker->generate());
            $result = $checker->checkCore();
            self::assertTrue($result['manifest']);
            self::assertSame([], $result['modified']);
            self::assertSame([], $result['missing']);

            $data = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            $files = $data['files'];
            self::assertIsArray($files);
            $files['src/Foundation/Version.php'] = str_repeat('0', 64);
            $files['src/Gone.php'] = str_repeat('0', 64);
            unset($files['composer.json']);
            file_put_contents($manifest, json_encode(['files' => $files] + $data, JSON_THROW_ON_ERROR));
            $result = $checker->checkCore();
            self::assertSame(['src/Foundation/Version.php'], $result['modified']);
            self::assertSame(['src/Gone.php'], $result['missing']);
            self::assertSame(['composer.json'], $result['added']);
        } finally {
            $existing === null ? @unlink($manifest) : file_put_contents($manifest, $existing);
            @rmdir(dirname($manifest));
        }
    }

    public function testTheChecksumIgnoresOnlyTheSignatureFile(): void
    {
        $directory = $this->placePlugin(self::SAMPLES . '/sample-notes');
        $before = PackageChecksum::of($directory);
        file_put_contents($directory . '/signature.json', '{}');
        self::assertSame($before, PackageChecksum::of($directory));
        file_put_contents($directory . '/README.md', 'changed');
        self::assertNotSame($before, PackageChecksum::of($directory));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function rebootWith(array $config): void
    {
        $this->reboot($config);
        $this->actAs(null);
    }

    private function sign(string $directory, string $keyId, string $secretKey): void
    {
        @unlink($directory . '/signature.json');
        $manifest = json_decode((string) file_get_contents($directory . '/plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsString($manifest['version']);
        if ($secretKey === '') {
            self::fail('A secret key is needed.');
        }
        $message = PackageChecksum::signedMessage('plugin', 'sample-notes', $manifest['version'], PackageChecksum::of($directory));
        file_put_contents($directory . '/signature.json', json_encode([
            'key_id' => $keyId,
            'algorithm' => 'ed25519',
            'signature' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
        ], JSON_THROW_ON_ERROR));
    }

    private function expectRefusal(string $key, callable $step): void
    {
        try {
            $step();
            self::fail('Expected ' . $key);
        } catch (ExtensionException $e) {
            self::assertSame($key, $e->key, $e->getMessage());
        }
    }
}
