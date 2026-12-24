<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Marketplace;

use Cms\Backup\Backup;
use Cms\Backup\BackupService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\Marketplace\MarketplaceInstaller;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryPackage;
use Cms\Extension\Marketplace\RegistryVersion;
use Cms\Extension\Package\SignatureStatus;
use Cms\Foundation\Paths;
use Cms\Tools\Release\KeyFile;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Installing and updating from a registry (ADR-044): every check between
 * the index and the files, downgrades, withdrawn versions, capabilities and
 * rollback.
 */
#[CoversClass(MarketplaceInstaller::class)]
final class MarketplaceInstallTest extends MarketplaceTestCase
{
    public function testAListedPluginIsInstalledVerifiedAndAudited(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();

        $this->expectRefusal('marketplace.error.not_present', fn() => $this->installer()->update('plugin', 'sample-notes'));
        $result = $this->installer()->install('plugin', 'sample-notes');

        self::assertSame(['plugin', 'sample-notes', '1.0.0', null, self::REGISTRY], [$result->type, $result->slug, $result->version, $result->from, $result->registry]);
        $record = $this->record('sample-notes');
        self::assertNotNull($record);
        self::assertSame(ExtensionRecord::INSTALLED, $record->status, 'Installed, not activated: the administrator grants its capabilities.');
        self::assertSame(SignatureStatus::VERIFIED, $record->signatureStatus);
        self::assertSame('acme-1', $record->signatureKeyId, 'The vendor key the registry vouches for is trusted without being configured.');
        $audit = $this->db->table('audit_log')->where('action', 'extension.marketplace.installed')->first();
        self::assertNotNull($audit);
        $context = json_decode(is_string($audit['context'] ?? null) ? $audit['context'] : '', true);
        self::assertIsArray($context);
        self::assertSame([self::REGISTRY, '1.0.0', 'acme-1'], [$context['registry'], $context['version'], $context['key_id']]);
        self::assertSame([], glob($this->paths()->extensions('.cms-marketplace/work-*')) ?: [], 'The work folder is removed.');

        $this->expectRefusal('marketplace.error.already_present', fn() => $this->installer()->install('plugin', 'sample-notes'));
        $this->expectRefusal('marketplace.error.not_listed', fn() => $this->installer()->install('plugin', 'other-plugin'));
        $this->expectRefusal('marketplace.error.not_listed', fn() => $this->installer()->install('theme', 'sample-notes'));
    }

    public function testThePolicyMustAllowSignedPackages(): void
    {
        $this->publish('1.0.0');
        $this->build();
        foreach (['none', 'development'] as $mode) {
            $this->trust($mode);
            self::assertFalse($this->installer()->allowed());
            $this->expectRefusal('marketplace.error.policy', fn() => $this->installer()->install('plugin', 'sample-notes'), $mode);
        }
        $this->trust('any');
        $this->refresh();
        self::assertTrue($this->installer()->allowed());
        $this->installer()->install('plugin', 'sample-notes');
        self::assertNotNull($this->record('sample-notes'));
    }

    public function testOnlySuperAdministratorsMayInstall(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();
        $this->actAs($this->createUser('editor@example.com', ['editor']));

        $this->expectException(AuthorizationException::class);
        $this->installer()->install('plugin', 'sample-notes');
    }

    public function testAPackageFileThatDiffersFromTheIndexIsRefused(): void
    {
        $this->publish('1.0.0');
        $index = $this->build();
        $this->trust();
        $this->refresh();
        $download = $this->registryDir . '/' . ($index->package('plugin', 'sample-notes')?->versions[0]->download ?? '');

        // Same size, other bytes.
        $bytes = (string) file_get_contents($download);
        file_put_contents($download, substr($bytes, 0, -1) . chr(ord($bytes[strlen($bytes) - 1]) ^ 1));
        $this->expectRefusal('marketplace.error.archive_mismatch', fn() => $this->installer()->install('plugin', 'sample-notes'));
        self::assertDirectoryDoesNotExist($this->paths()->extensions('plugins/sample-notes'), 'Nothing is placed.');
        self::assertNull($this->record('sample-notes'));
    }

    public function testTheFilesMustMatchTheChecksumAndCapabilitiesOfTheIndex(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();

        $this->resign(fn(RegistryIndex $index): RegistryIndex => self::withVersion($index, static fn(RegistryVersion $v): RegistryVersion => self::copyVersion($v, checksum: str_repeat('a', 64))));
        $this->refresh();
        $this->expectRefusal('marketplace.error.checksum_mismatch', fn() => $this->installer()->install('plugin', 'sample-notes'));

        $this->resign(fn(RegistryIndex $index): RegistryIndex => self::withVersion($index, static fn(RegistryVersion $v): RegistryVersion => self::copyVersion($v, capabilities: ['database'])));
        $this->refresh();
        $this->expectRefusal('marketplace.error.package_mismatch', fn() => $this->installer()->install('plugin', 'sample-notes'), 'The index must state every capability the package asks for.');
        self::assertDirectoryDoesNotExist($this->paths()->extensions('plugins/sample-notes'));
    }

    public function testTheVendorKeyMustBeListedNotRevokedAndTheOneThatSigned(): void
    {
        $this->publish('1.0.0');
        $other = KeyFile::generate($this->scratch . '/keys/other.key', 'other-1');
        $this->workspace->addVendor('other-1', 'Other', base64_encode($other->publicKey));
        $this->build();
        $this->trust();

        // The index says another listed key signed it: the vendor signature does not verify with that key.
        $this->resign(fn(RegistryIndex $index): RegistryIndex => self::withVersion($index, static fn(RegistryVersion $v): RegistryVersion => self::copyVersion($v, keyId: 'other-1')));
        $this->refresh();
        $this->expectRefusal('marketplace.error.signature', fn() => $this->installer()->install('plugin', 'sample-notes'));

        $this->workspace->revokeVendor('acme-1', 'The key was leaked.');
        $this->workspace->build($this->registryKey, $this->now());
        $index = $this->workspace->build($this->registryKey, $this->now());
        self::assertTrue($index->vendors['acme-1']->revoked);
        self::assertSame(3, $index->serial, 'The first build reuses serial 2, which a site refuses; the second is accepted.');
        $this->refresh();
        $this->expectRefusal('marketplace.error.vendor_key', fn() => $this->installer()->install('plugin', 'sample-notes'));
        self::assertNull($this->record('sample-notes'));
    }

    public function testWithdrawnAndIncompatibleVersionsAreNeverChosen(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0', ['requires' => ['cms' => '>=99.0', 'php' => '>=8.3']]);
        $this->workspace->yank('plugin', 'sample-notes', '1.0.0', 'Broken migration.');
        $this->build();
        $this->trust();
        $this->refresh();

        $this->expectRefusal('marketplace.error.no_version', fn() => $this->installer()->install('plugin', 'sample-notes'));
        $this->expectRefusal('marketplace.error.yanked', fn() => $this->installer()->install('plugin', 'sample-notes', '1.0.0'));
        $this->expectRefusal('marketplace.error.incompatible', fn() => $this->installer()->install('plugin', 'sample-notes', '1.1.0'));
        $this->expectRefusal('marketplace.error.version_not_listed', fn() => $this->installer()->install('plugin', 'sample-notes', '9.9.9'));
    }

    public function testAnUpdateKeepsThePluginActiveTakesABackupAndKeepsThePreviousCopy(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes');
        $this->plugins()->activate('sample-notes');
        $this->expectRefusal('marketplace.error.up_to_date', fn() => $this->installer()->update('plugin', 'sample-notes'));

        $this->publish('1.1.0');
        $this->workspace->build($this->registryKey, $this->now()->modify('+1 minute'));
        $this->refresh();
        $result = $this->installer()->update('plugin', 'sample-notes');

        self::assertSame(['1.1.0', '1.0.0', false], [$result->version, $result->from, $result->deactivated]);
        $record = $this->record('sample-notes');
        self::assertSame(['1.1.0', ExtensionRecord::ACTIVE], [$record?->version, $record?->status]);
        self::assertNotNull($result->backup, 'A database backup is taken first.');
        $backups = $this->app->make(BackupService::class)->list();
        self::assertCount(1, $backups);
        self::assertSame(Backup::PRE_UPDATE, $backups[0]->trigger);
        self::assertFileExists($this->paths()->extensions('.cms-marketplace/previous/plugin-sample-notes/plugin.json'), 'The previous version is kept.');
        self::assertStringContainsString('"1.0.0"', (string) file_get_contents($this->paths()->extensions('.cms-marketplace/previous/plugin-sample-notes/plugin.json')));
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'extension.marketplace.updated')->count());

        $this->expectRefusal('marketplace.error.not_newer', fn() => $this->installer()->update('plugin', 'sample-notes', '1.0.0'), 'Downgrades are refused.');
    }

    public function testAnUpdateWithoutABackupWhenAsked(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0');
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes', '1.0.0');

        $result = $this->installer()->update('plugin', 'sample-notes', null, null, false);

        self::assertNull($result->backup);
        self::assertSame([], $this->app->make(BackupService::class)->list());
        self::assertSame('1.1.0', $this->record('sample-notes')?->version);
    }

    public function testANewCapabilityDeactivatesThePluginUntilItIsGranted(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0', ['permissions' => ['database', 'admin.pages', 'routes.public', 'twig.extensions', 'audit.write', 'mail.send']]);
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes', '1.0.0');
        $this->plugins()->activate('sample-notes');

        $result = $this->installer()->update('plugin', 'sample-notes', null, null, false);

        self::assertTrue($result->deactivated);
        $record = $this->record('sample-notes');
        self::assertSame(['1.1.0', ExtensionRecord::INACTIVE], [$record?->version, $record?->status]);
        self::assertNotContains('mail.send', $record->granted ?? [], 'A new capability is never granted silently.');
        $this->plugins()->activate('sample-notes');
        self::assertContains('mail.send', $this->record('sample-notes')->granted ?? []);
    }

    public function testANewCapabilityIsRefusedWhileActivePluginsDependOnIt(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0', ['permissions' => ['database', 'admin.pages', 'routes.public', 'twig.extensions', 'audit.write', 'mail.send']]);
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes', '1.0.0');
        $this->plugins()->activate('sample-notes');
        $this->placePlugin(self::FIXTURES . '/ticker', ['requires' => ['plugins' => ['sample-notes' => '^1.0']]]);
        $this->plugins()->install('ticker');
        $this->plugins()->activate('ticker');

        $this->expectRefusal('extensions.error.capabilities_required_by', fn() => $this->installer()->update('plugin', 'sample-notes', null, null, false));

        $record = $this->record('sample-notes');
        self::assertSame(['1.0.0', ExtensionRecord::ACTIVE], [$record?->version, $record?->status]);
        self::assertStringContainsString('"1.0.0"', (string) file_get_contents($this->paths()->extensions('plugins/sample-notes/plugin.json')), 'The old files are put back.');
    }

    public function testAFailedUpdateRestoresThePreviousFiles(): void
    {
        $this->publish('1.0.0');
        $this->publish('1.1.0', [], static function (string $directory): void {
            file_put_contents($directory . '/migrations/2026_12_20_000000_break.php', "<?php\n\ndeclare(strict_types=1);\n\nuse Cms\\Extension\\Api\\Database\\PluginMigration;\nuse Cms\\Extension\\Api\\Database\\Schema;\n\nreturn new class extends PluginMigration {\n    public function up(Schema \$schema): void\n    {\n        throw new \\RuntimeException('This migration fails.');\n    }\n\n    public function down(Schema \$schema): void {}\n};\n");
        });
        $this->build();
        $this->trust();
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes', '1.0.0');
        $this->plugins()->activate('sample-notes');

        $this->expectRefusal('marketplace.error.update_failed', fn() => $this->installer()->update('plugin', 'sample-notes', null, null, false));

        self::assertStringContainsString('"1.0.0"', (string) file_get_contents($this->paths()->extensions('plugins/sample-notes/plugin.json')));
        self::assertFileDoesNotExist($this->paths()->extensions('plugins/sample-notes/migrations/2026_12_20_000000_break.php'));
        self::assertSame('1.0.0', $this->record('sample-notes')?->version);
        self::assertSame([], glob($this->paths()->extensions('.cms-marketplace/swap-*')) ?: []);
    }

    public function testASiteWithoutInternetInstallsTheRegistrysFileAndOnlyThatFile(): void
    {
        $zip = $this->publish('1.0.0');
        $this->publish('1.1.0');
        $this->build();
        $this->trust(remote: true);
        $this->refresh();
        $this->transport()->offline = true;
        $this->expectRefusal('marketplace.error.download_failed', fn() => $this->installer()->install('plugin', 'sample-notes', '1.0.0'));

        $other = $this->scratch . '/upload-other.zip';
        copy($this->scratch . '/sample-notes-1.1.0.zip', $other);
        $this->expectRefusal('marketplace.error.archive_mismatch', fn() => $this->installer()->install('plugin', 'sample-notes', '1.0.0', $other));

        $upload = $this->scratch . '/upload.zip';
        copy($zip, $upload);
        $result = $this->installer()->install('plugin', 'sample-notes', '1.0.0', $upload);
        self::assertSame('1.0.0', $result->version);
        self::assertFileDoesNotExist($upload, 'The uploaded file is removed.');
    }

    public function testRemotePackagesAreFetchedBesideTheIndex(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(remote: true);
        $this->refresh();
        $this->installer()->install('plugin', 'sample-notes');

        self::assertSame([
            'https://registry.test/index.json',
            'https://registry.test/index.json.sig',
            'https://registry.test/packages/plugin/sample-notes/sample-notes-1.0.0.zip',
        ], $this->transport()->requested);
    }

    private function installer(): MarketplaceInstaller
    {
        return $this->app->make(MarketplaceInstaller::class);
    }

    private function paths(): Paths
    {
        return $this->app->make(Paths::class);
    }

    /**
     * @param callable(RegistryVersion): RegistryVersion $change applied to every version of sample-notes
     */
    private static function withVersion(RegistryIndex $index, callable $change): RegistryIndex
    {
        $packages = $index->packages;
        $package = $packages['plugin:sample-notes'];
        $packages['plugin:sample-notes'] = new RegistryPackage($package->type, $package->slug, $package->name, $package->summary, $package->vendor, $package->homepage, array_map($change, $package->versions));

        return new RegistryIndex($index->registry, $index->serial, $index->builtAt, $index->vendors, $packages);
    }

    /**
     * @param ?list<string> $capabilities
     */
    private static function copyVersion(RegistryVersion $v, ?string $checksum = null, ?array $capabilities = null, ?string $keyId = null): RegistryVersion
    {
        return new RegistryVersion($v->version, $v->releasedAt, $v->download, $v->size, $v->archiveSha256, $checksum ?? $v->checksum, $keyId ?? $v->keyId, $v->requiresCms, $v->requiresPhp, $capabilities ?? $v->capabilities, $v->reviewedAt, $v->reviewSha256, $v->findingsAccepted, $v->yank);
    }
}
