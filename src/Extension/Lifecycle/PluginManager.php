<?php

declare(strict_types=1);

namespace Cms\Extension\Lifecycle;

use Cms\Auth\User\UserRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Auth\PermissionRegistrarInterface;
use Cms\Extension\Api\Capability;
use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Package\InstallPolicy;
use Cms\Extension\Package\PackageChecksum;
use Cms\Extension\Package\SignatureStatus;
use Cms\Extension\Package\SignatureVerifier;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Extension\Plugin\PluginManifest;
use Cms\Extension\Runtime\LoadedPlugin;
use Cms\Extension\Runtime\PluginContextImpl;
use Cms\Extension\Runtime\PluginLoader;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\PluginState;
use Cms\Extension\Runtime\Registration;
use Cms\Extension\Runtime\Services\PluginFilesService;
use Cms\Extension\Runtime\StateFile;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;
use Cms\Foundation\Version;
use Cms\Foundation\VersionConstraint;
use Cms\Security\ActorContext;
use Cms\Settings\SettingsRepository;
use Cms\Theme\AssetPublisher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The plugin lifecycle (ADR-029): install, activate, deactivate, upgrade and
 * uninstall. Every step needs `extensions.manage`, follows the install
 * policy, is audited with the package checksum and signature status, and
 * rewrites the state file the loader reads.
 *
 * @internal
 */
final readonly class PluginManager
{
    public function __construct(
        private PluginDiscovery $discovery,
        private ExtensionRepository $records,
        private StateFile $state,
        private PluginMigrator $migrator,
        private InstallPolicy $policy,
        private SignatureVerifier $signatures,
        private AssetPublisher $assets,
        private PermissionRegistrarInterface $permissions,
        private SettingsRepository $settings,
        private Paths $paths,
        private Application $app,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ActorContext $actors,
        private UserRepository $users,
    ) {}

    /**
     * Installs a plugin found in extensions/plugins: checks the manifest,
     * requirements, checksum and signature, runs its migrations and install().
     *
     * @throws ExtensionException
     */
    public function install(string $slug): ExtensionRecord
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $this->requireInstallAllowed();
        if ($this->records->find('plugin', $slug) !== null) {
            throw new ExtensionException('extensions.error.already_installed', ['plugin' => $slug]);
        }
        $manifest = $this->manifest($slug);
        $this->checkRequirements($manifest, false);
        [$checksum, $signature] = $this->verify($manifest);
        $this->checkMigrationsCapability($manifest);
        $loaded = $this->instantiate($manifest, $manifest->capabilities);

        $now = $this->clock->now();
        $this->records->insert([
            'type' => 'plugin',
            'slug' => $slug,
            'version' => $manifest->version,
            'status' => ExtensionRecord::INSTALLED,
            'manifest' => json_encode($manifest->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'manifest_hash' => hash('sha256', (string) file_get_contents($manifest->path . '/plugin.json')),
            'package_checksum' => $checksum,
            'signature_status' => $signature->status,
            'signature_key_id' => $signature->keyId,
            'permissions_requested' => json_encode($manifest->capabilities, JSON_THROW_ON_ERROR),
            'permissions_granted' => '[]',
            'installed_by' => $this->currentUserId(),
            'installed_at' => $now,
            'updated_at' => $now,
        ]);
        $record = $this->record($slug);

        try {
            $this->migrator->migrate($manifest);
            if ($loaded->instance instanceof InstallablePluginInterface) {
                $loaded->instance->install($this->context($loaded));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Installing plugin {plugin} failed: {message}', ['plugin' => $slug, 'message' => $e->getMessage(), 'exception' => $e]);
            try {
                $this->migrator->rollbackAll($manifest);
            } catch (\Throwable) {
                $this->migrator->purge($slug);
            }
            $this->records->delete($record->id);

            throw new ExtensionException('extensions.error.install_failed', ['plugin' => $slug, 'message' => $e->getMessage()], $e);
        }

        $this->audit->record('extension.plugin.installed', 'extension', 'plugin:' . $slug, $this->auditContext($record));

        return $record;
    }

    /**
     * Activates an installed plugin, granting all of the capabilities its
     * manifest requests (they are granted as a whole).
     *
     * @throws ExtensionException
     */
    public function activate(string $slug): ExtensionRecord
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $this->requireInstallAllowed();
        $record = $this->record($slug);
        if ($record->isActive()) {
            throw new ExtensionException('extensions.error.already_active', ['plugin' => $slug]);
        }
        $manifest = $this->manifest($slug);
        if ($manifest->version !== $record->version) {
            throw new ExtensionException('extensions.error.upgrade_pending', ['plugin' => $slug, 'version' => $manifest->version]);
        }
        $this->checkRequirements($manifest, true);
        $this->checkUnchanged($manifest, $record);
        $loaded = $this->instantiate($manifest, $manifest->capabilities);

        $this->permissions->register($loaded->registration->permissions, 'plugin:' . $slug);
        $this->publishAssets($manifest);
        $now = $this->clock->now();
        $this->records->update($record->id, [
            'status' => ExtensionRecord::ACTIVE,
            'permissions_granted' => json_encode($manifest->capabilities, JSON_THROW_ON_ERROR),
            'activated_at' => $now,
            'updated_at' => $now,
            'last_error' => null,
            'failed_at' => null,
        ]);
        $this->syncState();
        $record = $this->record($slug);
        $this->audit->record('extension.plugin.activated', 'extension', 'plugin:' . $slug, $this->auditContext($record) + ['capabilities' => $manifest->capabilities]);
        $this->app->make(PluginRuntime::class)->dispatch(Events::EXTENSION_ACTIVATED, ['type' => 'plugin', 'slug' => $slug, 'version' => $record->version]);

        return $record;
    }

    /**
     * @throws ExtensionException
     */
    public function deactivate(string $slug): ExtensionRecord
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $record = $this->record($slug);
        if (!in_array($record->status, [ExtensionRecord::ACTIVE, ExtensionRecord::FAILED], true)) {
            throw new ExtensionException('extensions.error.not_active', ['plugin' => $slug]);
        }
        $dependents = $this->activeDependents($slug);
        if ($dependents !== []) {
            throw new ExtensionException('extensions.error.required_by', ['plugin' => $slug, 'plugins' => implode(', ', $dependents)]);
        }
        $this->records->update($record->id, ['status' => ExtensionRecord::INACTIVE, 'updated_at' => $this->clock->now()]);
        $this->syncState();
        $record = $this->record($slug);
        $this->audit->record('extension.plugin.deactivated', 'extension', 'plugin:' . $slug, $this->auditContext($record));
        $this->app->make(PluginRuntime::class)->dispatch(Events::EXTENSION_DEACTIVATED, ['type' => 'plugin', 'slug' => $slug, 'version' => $record->version]);

        return $record;
    }

    /**
     * Upgrades an installed plugin to the newer version found on disk: its new
     * migrations, then upgrade(). An active plugin stays active unless the new
     * version requests capabilities that were not granted (ADR-044): then it
     * is deactivated, and activating it again grants them. Such an upgrade is
     * refused while active plugins require this one.
     *
     * @throws ExtensionException
     */
    public function upgrade(string $slug): ExtensionRecord
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $this->requireInstallAllowed();
        $record = $this->record($slug);
        $manifest = $this->manifest($slug);
        if (version_compare($manifest->version, $record->version, '<=')) {
            throw new ExtensionException('extensions.error.not_newer', ['plugin' => $slug, 'version' => $manifest->version, 'installed' => $record->version]);
        }
        $this->checkRequirements($manifest, $record->isActive());
        [$checksum, $signature] = $this->verify($manifest);
        $this->checkMigrationsCapability($manifest);
        $added = array_values(array_diff($manifest->capabilities, $record->granted));
        $deactivate = $record->isActive() && $added !== [];
        if ($deactivate && ($dependents = $this->activeDependents($slug)) !== []) {
            throw new ExtensionException('extensions.error.capabilities_required_by', ['plugin' => $slug, 'plugins' => implode(', ', $dependents), 'capabilities' => implode(', ', $added)]);
        }
        $loaded = $this->instantiate($manifest, $manifest->capabilities);

        try {
            $this->migrator->migrate($manifest);
            if ($loaded->instance instanceof InstallablePluginInterface) {
                $loaded->instance->upgrade($this->context($loaded), $record->version);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Upgrading plugin {plugin} failed: {message}', ['plugin' => $slug, 'message' => $e->getMessage(), 'exception' => $e]);

            throw new ExtensionException('extensions.error.upgrade_failed', ['plugin' => $slug, 'message' => $e->getMessage()], $e);
        }

        $values = [
            'version' => $manifest->version,
            'manifest' => json_encode($manifest->raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'manifest_hash' => hash('sha256', (string) file_get_contents($manifest->path . '/plugin.json')),
            'package_checksum' => $checksum,
            'signature_status' => $signature->status,
            'signature_key_id' => $signature->keyId,
            'permissions_requested' => json_encode($manifest->capabilities, JSON_THROW_ON_ERROR),
            'updated_at' => $this->clock->now(),
        ];
        if ($deactivate) {
            $values['status'] = ExtensionRecord::INACTIVE;
        } elseif ($record->isActive()) {
            $values['permissions_granted'] = json_encode($manifest->capabilities, JSON_THROW_ON_ERROR);
            $this->permissions->register($loaded->registration->permissions, 'plugin:' . $slug);
            $this->publishAssets($manifest);
        }
        $this->records->update($record->id, $values);
        if ($record->isActive()) {
            $this->syncState();
        }
        $upgraded = $this->record($slug);
        $this->audit->record('extension.plugin.upgraded', 'extension', 'plugin:' . $slug, $this->auditContext($upgraded) + ['from' => $record->version]
            + ($deactivate ? ['deactivated_for_capabilities' => $added] : []));
        if ($deactivate) {
            $this->app->make(PluginRuntime::class)->dispatch(Events::EXTENSION_DEACTIVATED, ['type' => 'plugin', 'slug' => $slug, 'version' => $upgraded->version]);
        }

        return $upgraded;
    }

    /**
     * Uninstalls an inactive plugin. Without keepData its tables, migration
     * log, settings, private files and permissions are removed too. The files
     * in extensions/plugins stay: the operator deletes them (SECURITY.md §8.1).
     *
     * @throws ExtensionException
     */
    public function uninstall(string $slug, bool $keepData): void
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $record = $this->record($slug);
        if ($record->isActive()) {
            throw new ExtensionException('extensions.error.deactivate_first', ['plugin' => $slug]);
        }
        $dependents = $this->installedDependents($slug);
        if ($dependents !== []) {
            throw new ExtensionException('extensions.error.required_by', ['plugin' => $slug, 'plugins' => implode(', ', $dependents)]);
        }

        $manifest = $this->discovery->find($slug);
        $warnings = [];
        if ($manifest !== null && $manifest->version === $record->version) {
            try {
                $loaded = $this->instantiate($manifest, $record->requested);
                if ($loaded->instance instanceof InstallablePluginInterface) {
                    $loaded->instance->uninstall($this->context($loaded), $keepData);
                }
            } catch (\Throwable $e) {
                // A broken plugin must still be removable: note the error and go on.
                $this->logger->warning('Plugin {plugin} uninstall() failed: {message}', ['plugin' => $slug, 'message' => $e->getMessage(), 'exception' => $e]);
                $warnings[] = 'uninstall: ' . mb_substr($e->getMessage(), 0, 500);
            }
        }

        $dropped = [];
        if (!$keepData) {
            if ($manifest !== null) {
                try {
                    $this->migrator->rollbackAll($manifest);
                } catch (\Throwable $e) {
                    $warnings[] = 'rollback: ' . mb_substr($e->getMessage(), 0, 500);
                }
            }
            $dropped = $this->migrator->purge($slug);
            $this->settings->deleteNamespace(Registration::settingsNamespace($slug));
            PluginFilesService::removeAll($this->paths, $slug);
            $this->permissions->unregister($this->records->permissionKeys('plugin:' . $slug), 'plugin:' . $slug);
        }
        $this->assets->unpublish('plugin-' . $slug);
        $this->records->delete($record->id);
        $this->syncState();
        $this->audit->record('extension.plugin.uninstalled', 'extension', 'plugin:' . $slug, $this->auditContext($record) + [
            'keep_data' => $keepData,
            'dropped_tables' => $dropped,
            'warnings' => $warnings,
        ]);
    }

    /**
     * Rewrites the state file from the active plugins in the extensions table
     * (`bin/cms extension:sync`).
     *
     * @return array<string, PluginState>
     */
    public function syncState(): array
    {
        $states = [];
        foreach ($this->records->all('plugin') as $slug => $record) {
            if (!$record->isActive()) {
                continue;
            }
            $state = self::stateOf($record);
            if ($state !== null) {
                $states[$slug] = $state;
            }
        }
        $this->state->write($states);

        return $states;
    }

    public static function stateOf(ExtensionRecord $record): ?PluginState
    {
        $autoload = [];
        $psr4 = is_array($record->manifest['autoload'] ?? null) ? ($record->manifest['autoload']['psr-4'] ?? null) : null;
        foreach (is_array($psr4) ? $psr4 : [] as $namespace => $directory) {
            if (is_string($directory)) {
                $autoload[(string) $namespace] = rtrim($directory, '/');
            }
        }

        return PluginState::fromArray($record->slug, [
            'version' => $record->version,
            'entry' => $record->manifest['entry'] ?? null,
            'autoload' => $autoload,
            'capabilities' => $record->granted,
        ]);
    }

    /**
     * Whether the plugin's files still match the checksum recorded at install
     * or upgrade (the integrity check).
     */
    public function isModified(ExtensionRecord $record): ?bool
    {
        $directory = $this->paths->extensions('plugins/' . $record->slug);
        if ($record->checksum === null || !is_dir($directory)) {
            return null;
        }
        try {
            return !hash_equals($record->checksum, PackageChecksum::of($directory));
        } catch (\UnexpectedValueException) {
            return true;
        }
    }

    private function currentUserId(): ?int
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::User && $actor->id !== null ? $this->users->findByUuid($actor->id)?->id : null;
    }

    private function requireInstallAllowed(): void
    {
        if (!$this->policy->allowsInstall()) {
            throw new ExtensionException('extensions.error.policy_disabled');
        }
    }

    private function record(string $slug): ExtensionRecord
    {
        return $this->records->find('plugin', $slug) ?? throw new ExtensionException('extensions.error.not_installed', ['plugin' => $slug]);
    }

    private function manifest(string $slug): PluginManifest
    {
        $this->discovery->forget();
        $found = $this->discovery->all()[$slug] ?? null;
        if ($found === null) {
            throw new ExtensionException('extensions.error.not_found', ['plugin' => $slug]);
        }
        if ($found['manifest'] === null) {
            throw new ExtensionException('extensions.error.invalid_manifest', ['plugin' => $slug]);
        }

        return $found['manifest'];
    }

    /**
     * @param bool $active whether required plugins must be active (activation) or only installed
     */
    private function checkRequirements(PluginManifest $manifest, bool $active): void
    {
        if (!VersionConstraint::satisfies($manifest->requiresCms, Version::CORE)) {
            throw new ExtensionException('extensions.error.requires_cms', ['constraint' => $manifest->requiresCms, 'version' => Version::CORE]);
        }
        if (!VersionConstraint::satisfies($manifest->requiresPhp, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION)) {
            throw new ExtensionException('extensions.error.requires_php', ['constraint' => $manifest->requiresPhp, 'version' => PHP_VERSION]);
        }
        $requires = is_array($manifest->raw['requires'] ?? null) ? $manifest->raw['requires'] : [];
        foreach (is_array($requires['extensions'] ?? null) ? $requires['extensions'] : [] as $extension) {
            if (is_string($extension) && !extension_loaded($extension)) {
                throw new ExtensionException('extensions.error.requires_extension', ['extension' => $extension]);
            }
        }
        foreach ($manifest->requiredPlugins as $required => $constraint) {
            $record = $this->records->find('plugin', $required);
            if ($record === null || ($active && !$record->isActive()) || !VersionConstraint::satisfies($constraint, $record->version)) {
                throw new ExtensionException($active ? 'extensions.error.requires_active_plugin' : 'extensions.error.requires_plugin', ['plugin' => $required, 'constraint' => $constraint]);
            }
        }
    }

    /**
     * @return array{0: string, 1: SignatureStatus}
     */
    private function verify(PluginManifest $manifest): array
    {
        try {
            $checksum = PackageChecksum::of($manifest->path);
        } catch (\UnexpectedValueException $e) {
            throw new ExtensionException('extensions.error.package_links', ['plugin' => $manifest->slug], $e);
        }
        $signature = $this->signatures->verify($manifest->path, 'plugin', $manifest->slug, $manifest->version, $checksum);
        if ($signature->isInvalid()) {
            throw new ExtensionException('extensions.error.signature_invalid', ['plugin' => $manifest->slug, 'reason' => (string) $signature->reason]);
        }
        // signed_only governs uploads: packages the operator placed on the server are trusted (ADR-029).

        return [$checksum, $signature];
    }

    /** Refuses to activate a package whose files changed since it was installed or upgraded. */
    private function checkUnchanged(PluginManifest $manifest, ExtensionRecord $record): void
    {
        if ($record->checksum === null) {
            return;
        }
        try {
            $checksum = PackageChecksum::of($manifest->path);
        } catch (\UnexpectedValueException $e) {
            throw new ExtensionException('extensions.error.package_links', ['plugin' => $manifest->slug], $e);
        }
        if (!hash_equals($record->checksum, $checksum)) {
            throw new ExtensionException('extensions.error.modified', ['plugin' => $manifest->slug]);
        }
    }

    private function checkMigrationsCapability(PluginManifest $manifest): void
    {
        $files = glob($manifest->path . '/migrations/*.php') ?: [];
        if ($files !== [] && !in_array(Capability::DATABASE, $manifest->capabilities, true)) {
            throw new ExtensionException('extensions.error.migrations_need_database', ['plugin' => $manifest->slug]);
        }
    }

    /**
     * @param list<string> $capabilities
     */
    private function instantiate(PluginManifest $manifest, array $capabilities): LoadedPlugin
    {
        $state = new PluginState($manifest->slug, $manifest->version, $manifest->entry, $manifest->autoload, $capabilities);
        try {
            return PluginLoader::instantiate($state, $manifest->path);
        } catch (\Throwable $e) {
            throw new ExtensionException('extensions.error.load_failed', ['plugin' => $manifest->slug, 'message' => $e->getMessage()], $e);
        }
    }

    private function context(LoadedPlugin $plugin): PluginContextImpl
    {
        return new PluginContextImpl($plugin, $this->app);
    }

    private function publishAssets(PluginManifest $manifest): void
    {
        if (is_dir($manifest->path . '/assets')) {
            $this->assets->publishDirectory($manifest->path . '/assets', 'plugin-' . $manifest->slug, $manifest->version);
        }
    }

    /**
     * @return list<string>
     */
    private function activeDependents(string $slug): array
    {
        return array_values(array_map(
            static fn(ExtensionRecord $record): string => $record->slug,
            array_filter($this->records->all('plugin'), static fn(ExtensionRecord $record): bool => $record->isActive() && self::requires($record, $slug)),
        ));
    }

    /**
     * @return list<string>
     */
    private function installedDependents(string $slug): array
    {
        return array_values(array_map(
            static fn(ExtensionRecord $record): string => $record->slug,
            array_filter($this->records->all('plugin'), static fn(ExtensionRecord $record): bool => self::requires($record, $slug)),
        ));
    }

    private static function requires(ExtensionRecord $record, string $slug): bool
    {
        $requires = is_array($record->manifest['requires'] ?? null) ? $record->manifest['requires'] : [];

        return is_array($requires['plugins'] ?? null) && array_key_exists($slug, $requires['plugins']);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditContext(ExtensionRecord $record): array
    {
        return [
            'version' => $record->version,
            'checksum' => $record->checksum,
            'signature' => $record->signatureStatus,
            'signer' => $record->signatureKeyId,
        ];
    }
}
