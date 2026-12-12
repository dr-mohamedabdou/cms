<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Package\PackageUploader;
use Cms\Extension\Package\SignatureStatus;
use Cms\Foundation\Paths;
use Cms\Tests\Support\TestClient;
use Cms\Tests\Support\ThemeFixtures;
use Cms\Theme\ThemeRegistry;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;

/**
 * Plugin and theme zip uploads under the install policy (ADR-029).
 */
#[CoversClass(PackageUploader::class)]
#[RequiresPhpExtension('zip')]
final class PackageUploadTest extends ExtensionTestCase
{
    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = sys_get_temp_dir() . '/cms-packages-' . bin2hex(random_bytes(6));
        mkdir($this->scratch);
    }

    protected function tearDown(): void
    {
        ThemeFixtures::remove($this->scratch);
        parent::tearDown();
    }

    public function testTheDefaultPolicyAllowsNoUploads(): void
    {
        $this->expectRefusal('extensions.error.upload_disabled', fn() => $this->upload($this->zipOf(self::SAMPLES . '/sample-notes'), 'plugin'));
        self::assertDirectoryDoesNotExist($this->paths()->extensions('plugins/sample-notes'));
    }

    public function testAnUnsignedPluginIsPlacedUnderTheDevelopmentPolicyAndThenInstalled(): void
    {
        $this->policy('any');
        $archive = $this->zipOf(self::SAMPLES . '/sample-notes');

        $package = $this->upload($archive, 'plugin');

        self::assertSame(['plugin', 'sample-notes', SignatureStatus::UNSIGNED], [$package->type, $package->slug, $package->signature]);
        self::assertSame(PackageChecksum::of(self::SAMPLES . '/sample-notes'), PackageChecksum::of($this->paths()->extensions('plugins/sample-notes')), 'The files are placed unchanged.');
        self::assertFileDoesNotExist($archive, 'The uploaded file is deleted.');
        self::assertSame([], glob($this->paths()->storage('tmp/package-*')) ?: [], 'The temporary folder is removed.');
        self::assertNull($this->record('sample-notes'), 'An upload only places the plugin; it is not installed.');
        $audit = $this->db->table('audit_log')->where('action', 'extension.plugin.uploaded')->first();
        self::assertNotNull($audit);

        $this->plugins()->install('sample-notes');
        self::assertSame(ExtensionRecord::INSTALLED, $this->record('sample-notes')?->status);
    }

    public function testSignedOnlyNeedsATrustedSignatureAndAnInvalidOneIsAlwaysRefused(): void
    {
        $keys = sodium_crypto_sign_keypair();
        $trusted = ['test-key' => base64_encode(sodium_crypto_sign_publickey($keys))];
        $this->policy('signed_only', $trusted);
        $source = $this->copyOf(self::SAMPLES . '/sample-notes');

        $this->expectRefusal('extensions.error.upload_unsigned', fn() => $this->upload($this->zipOf($source), 'plugin'));

        $this->sign($source, 'plugin', 'sample-notes', 'test-key', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->upload($this->zipOf($source), 'plugin'));
        $this->policy('any', $trusted);
        $this->expectRefusal('extensions.error.signature_invalid', fn() => $this->upload($this->zipOf($source), 'plugin'));
        self::assertDirectoryDoesNotExist($this->paths()->extensions('plugins/sample-notes'));

        $this->policy('signed_only', $trusted);
        $this->sign($source, 'plugin', 'sample-notes', 'test-key', sodium_crypto_sign_secretkey($keys));
        $package = $this->upload($this->zipOf($source), 'plugin');
        self::assertSame(SignatureStatus::VERIFIED, $package->signature);

        $this->plugins()->install('sample-notes');
        self::assertSame(SignatureStatus::VERIFIED, $this->record('sample-notes')?->signatureStatus);
    }

    public function testAnUploadNeverReplacesAPackage(): void
    {
        $this->policy('any');
        $existing = $this->placePlugin(self::SAMPLES . '/sample-notes');
        file_put_contents($existing . '/marker.txt', 'kept');

        $this->expectRefusal('extensions.error.upload_exists', fn() => $this->upload($this->zipOf(self::SAMPLES . '/sample-notes'), 'plugin'));
        self::assertSame('kept', file_get_contents($existing . '/marker.txt'));

        ThemeFixtures::installDefault($this->paths()->extensions('themes'));
        $this->expectRefusal('extensions.error.upload_exists', fn() => $this->upload($this->zipOf(dirname(__DIR__, 3) . '/extensions/themes/default'), 'theme'));
    }

    public function testAPluginWhoseFilesAreMissingButIsStillInstalledCannotBeUploadedAgain(): void
    {
        $this->policy('any');
        $this->placePlugin(self::SAMPLES . '/sample-notes');
        $this->plugins()->install('sample-notes');
        \Cms\Tests\Support\TestApplication::removeDirectory($this->paths()->extensions('plugins/sample-notes'));

        $this->expectRefusal('extensions.error.upload_exists', fn() => $this->upload($this->zipOf(self::SAMPLES . '/sample-notes'), 'plugin'));
    }

    public function testThemesAreValidatedAndMayContainNoPhp(): void
    {
        $this->policy('any');
        $theme = ThemeFixtures::write($this->scratch . '/src', 'uploaded', [], ['templates/home.html.twig' => '<p>Home</p>']);
        $package = $this->upload($this->zipOf($theme), 'theme');

        self::assertSame('uploaded', $package->slug);
        self::assertNotNull($this->service(ThemeRegistry::class)->find('uploaded'), 'The theme is listed at once.');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'extension.theme.uploaded')->count());

        $php = ThemeFixtures::write($this->scratch . '/src', 'with-php', [], ['templates/home.html.twig' => 'x', 'templates/helper.php' => '<?php echo 1;']);
        $this->expectRefusal('themes.error.code_file', fn() => $this->upload($this->zipOf($php), 'theme'));
        self::assertDirectoryDoesNotExist($this->paths()->extensions('themes/with-php'));

        $this->expectRefusal('extensions.error.manifest_missing', fn() => $this->upload($this->zipOf($theme, 'other-name'), 'plugin'), 'A theme is not a plugin.');
    }

    public function testTheFolderMustBeNamedAfterTheSlug(): void
    {
        $this->policy('any');

        $this->expectRefusal('extensions.error.slug_directory', fn() => $this->upload($this->zipOf(self::SAMPLES . '/sample-notes', 'renamed-notes'), 'plugin'));
        self::assertDirectoryDoesNotExist($this->paths()->extensions('plugins/renamed-notes'));
    }

    public function testOnlySuperAdministratorsMayUpload(): void
    {
        $this->policy('any');
        $editor = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($editor);

        $this->expectException(AuthorizationException::class);
        $this->upload($this->zipOf(self::SAMPLES . '/sample-notes'), 'plugin');
    }

    public function testTheUploadScreen(): void
    {
        $owner = $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $owner);
        self::assertStringNotContainsString('/admin/extensions/upload', (string) $client->get('/admin/extensions')->getBody(), 'No upload link while the policy refuses uploads.');
        self::assertStringContainsString('Uploading packages is not allowed', (string) $client->get('/admin/extensions/upload')->getBody());

        $this->policy('any');
        $client = $this->client();
        $this->signIn($client, $owner);
        self::assertStringContainsString('/admin/extensions/upload', (string) $client->get('/admin/extensions')->getBody());
        $form = (string) $client->get('/admin/extensions/upload')->getBody();
        self::assertStringContainsString('enctype="multipart/form-data"', $form);
        self::assertStringContainsString('name="package"', $form);

        $missing = $client->post('/admin/extensions/upload', ['type' => 'plugin']);
        self::assertSame(422, $missing->getStatusCode());
        self::assertStringContainsString('Choose a zip file to upload.', (string) $missing->getBody());

        $bad = $this->postPackage($client, 'plugin', '<?php echo 1;');
        self::assertSame(422, $bad->getStatusCode());
        self::assertStringContainsString('The file is not a valid zip archive.', (string) $bad->getBody());

        $theme = ThemeFixtures::write($this->scratch . '/src', 'uploaded', [], ['templates/home.html.twig' => '<p>Home</p>']);
        $done = $this->postPackage($client, 'theme', (string) file_get_contents($this->zipOf($theme)));
        self::assertSame(303, $done->getStatusCode());
        self::assertStringEndsWith('/admin/themes', $done->getHeaderLine('Location'));
        self::assertDirectoryExists($this->paths()->extensions('themes/uploaded'));

        $done = $this->postPackage($client, 'plugin', (string) file_get_contents($this->zipOf(self::SAMPLES . '/sample-notes')));
        self::assertSame(303, $done->getStatusCode());
        self::assertStringContainsString('The plugin sample-notes 1.0.0 was uploaded.', (string) $client->get('/admin/extensions')->getBody());
    }

    private function postPackage(TestClient $client, string $type, string $bytes): ResponseInterface
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cms-upload');
        file_put_contents($path, $bytes);
        $request = $client->request('POST', '/admin/extensions/upload')
            ->withParsedBody(['type' => $type, '_csrf' => $client->csrfToken()])
            ->withUploadedFiles(['package' => new UploadedFile($path, strlen($bytes), UPLOAD_ERR_OK, 'package.zip', 'application/zip')]);

        return $client->send($request);
    }

    private function upload(string $archive, string $type): \Cms\Extension\Package\UploadedPackage
    {
        return $this->service(PackageUploader::class)->upload($archive, $type);
    }

    /**
     * @param array<string, string> $trustedKeys
     */
    private function policy(string $mode, array $trustedKeys = []): void
    {
        $this->reboot(['security' => ['extensions' => ['install_mode' => $mode, 'trusted_keys' => $trustedKeys]]]);
        $this->actAs(null);
    }

    private function paths(): Paths
    {
        return $this->service(Paths::class);
    }

    private function copyOf(string $source): string
    {
        $target = $this->scratch . '/copy/' . basename($source);
        mkdir($target, 0o777, true);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $destination = $target . '/' . substr($file->getPathname(), strlen($source) + 1);
                $file->isDir() ? mkdir($destination) : copy($file->getPathname(), $destination);
            }
        }

        return $target;
    }

    /** Zips a directory under one top-level folder (its own name unless given). */
    private function zipOf(string $directory, ?string $folder = null): string
    {
        $file = $this->scratch . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::CREATE));
        $folder ??= basename($directory);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile()) {
                $zip->addFile($entry->getPathname(), $folder . '/' . substr($entry->getPathname(), strlen($directory) + 1));
            }
        }
        self::assertTrue($zip->close());

        return $file;
    }

    private function sign(string $directory, string $type, string $slug, string $keyId, string $secretKey): void
    {
        @unlink($directory . '/signature.json');
        $manifest = json_decode((string) file_get_contents($directory . '/' . $type . '.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsString($manifest['version']);
        if ($secretKey === '') {
            self::fail('A secret key is needed.');
        }
        $message = PackageChecksum::signedMessage($type, $slug, $manifest['version'], PackageChecksum::of($directory));
        file_put_contents($directory . '/signature.json', json_encode([
            'key_id' => $keyId,
            'algorithm' => 'ed25519',
            'signature' => base64_encode(sodium_crypto_sign_detached($message, $secretKey)),
        ], JSON_THROW_ON_ERROR));
    }

    private function expectRefusal(string $key, callable $step, string $message = ''): void
    {
        try {
            $step();
            self::fail('Expected ' . $key . ' ' . $message);
        } catch (ExtensionException $e) {
            self::assertSame($key, $e->key, $e->getMessage() . ' ' . $message);
        }
    }
}
