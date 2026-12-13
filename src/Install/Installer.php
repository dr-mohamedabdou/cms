<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Audit\AuditLogger;
use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Auth\Rbac\PermissionRegistry;
use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\Rbac\RbacSynchronizer;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\DatabaseException;
use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Schema\Schema;
use Cms\Extension\ExtensionException;
use Cms\Foundation\Paths;
use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Cms\I18n\LanguageService;
use Cms\Install\Requirements\RequirementsChecker;
use Cms\Platform\Identity\IdentityRepository;
use Cms\Platform\Identity\IdentityService;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsRegistry;
use Cms\Settings\SettingsRepository;
use Cms\Settings\SettingsService;
use Cms\StarterPack\PackLoader;
use Cms\StarterPack\StarterPackService;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * Installs the CMS (INSTALLATION.md §3–4, ADR-022). Steps, in order:
 *
 *  1. Check the installer is open and the server meets the requirements.
 *  2. Inspect the database (version, privileges, empty prefix).
 *  3. Generate the app key; run core migrations.
 *  4. Create the installation identity (UUIDv7, Ed25519 key pair, fingerprint).
 *  5. Store the site settings and enable the chosen languages.
 *  6. Register permissions and system roles; create the Super Administrator.
 *  7. Write config/app.php (chmod 600), then storage/installed.lock.
 *  8. Record the installation in the audit log.
 *
 * Any failure after step 2 drops the tables created, removes the written
 * config and lock, and throws InstallationFailedException. A chosen starter
 * pack is recorded (core.starter_packs.pending) and applied afterwards
 * through the normal services: `bin/cms pack:apply --pending`, which the CLI
 * installer runs, or System → Starter packs after a web install (ADR-029).
 */
final readonly class Installer
{
    public function __construct(
        private Paths $paths,
        private InstallationState $state,
        private RequirementsChecker $requirements,
        private DatabaseInspector $inspector,
        private ConfigWriter $configWriter,
        private LockFile $lock,
        private SettingsRegistry $settingsRegistry,
        private PermissionRegistry $permissions,
        private PasswordHasher $hasher,
        private PasswordPolicy $passwords,
        private ActorContext $actors,
        private RequestContext $requestContext,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
        private PackLoader $packs,
        private InstallToken $token,
    ) {}

    /**
     * @param bool $replaceConfig allow overwriting an existing config/app.php (CLI --force)
     *
     * @throws ValidationException for invalid input or database pre-flight failures
     * @throws InstallationFailedException when installation failed and was rolled back
     */
    public function install(InstallRequest $request, bool $replaceConfig = false, ?string $documentRoot = null): InstallResult
    {
        if (!$this->state->installerIsOpen()) {
            throw new InstallationFailedException('The CMS is already installed.');
        }
        if (!RequirementsChecker::passes($this->requirements->check($documentRoot, null))) {
            throw new InstallationFailedException('The server does not meet the requirements. Run the requirements check for details.');
        }
        if ($this->configWriter->exists() && !$replaceConfig) {
            throw new InstallationFailedException('config/app.php already exists. Remove it or use --force to replace it.');
        }

        $problem = $this->passwords->problem($request->adminPassword, [$request->adminEmail, $request->adminName]);
        if ($problem !== null) {
            throw ValidationException::single('admin_password', $problem);
        }

        if ($request->starterPack !== '') {
            try {
                $this->packs->load($request->starterPack);
            } catch (ExtensionException) {
                throw ValidationException::single('starter_pack', 'validation.starter_pack');
            }
        }

        $connection = new Connection($request->database);
        $this->inspector->inspect($connection);

        return $this->actors->runAs(Actor::system('installer'), fn(): InstallResult => $this->run($request, $connection));
    }

    private function run(InstallRequest $request, Connection $connection): InstallResult
    {
        $key = AppKey::generate();
        $configWritten = false;
        try {
            $schema = new Schema($connection);
            $migrator = new Migrator($connection, $schema, new MigrationRepository($connection, $schema, $this->clock), $this->logger);
            $migrator->addSource(new MigrationSource(MigrationSource::CORE, $this->paths->migrations()));
            $applied = $migrator->migrate(MigrationSource::CORE);
            $schemaVersion = $applied === [] ? 'none' : $applied[array_key_last($applied)];

            $audit = new AuditLogger($connection, $this->actors, $this->requestContext, $this->ids, $this->clock);
            $users = new UserRepository($connection, $this->ids, $this->clock);
            // The installer runs as the system actor, which RBAC allows everything.
            $authorizer = new RbacAuthorizer($this->actors, $users);
            $identity = (new IdentityService(new IdentityRepository($connection), new Encrypter(new Keyring($key)), $this->ids, $this->clock, $authorizer))
                ->create($request->baseUrl, $request->database->database, $request->environment->value, $schemaVersion);

            $settings = new SettingsService(new SettingsRepository($connection), $this->settingsRegistry, $authorizer, $this->clock, $connection, $audit, $this->events);
            $settings->setMany(CoreSettings::SITE, [
                'name' => $request->siteName,
                'base_url' => $request->baseUrl,
                'timezone' => $request->timezone,
            ]);
            if ($request->starterPack !== '') {
                // Applied after installation through the normal services: by the
                // CLI right away, or offered to the administrator after a web install.
                $settings->setMany(StarterPackService::NAMESPACE, ['pending' => ['slug' => $request->starterPack, 'sample' => $request->starterPackSample]]);
            }
            (new LanguageService(new LanguageRepository($connection), $authorizer, $audit, $this->clock))
                ->configure($request->languages, $request->defaultLanguage);

            (new RbacSynchronizer($connection, $this->permissions, $this->clock))->sync();
            $admin = $users->create($request->adminEmail, $request->adminName, $this->hasher->hash($request->adminPassword), UserStatus::Active, $request->defaultLanguage);
            $users->setRoles($admin->id, [SystemRoles::SUPER_ADMIN]);

            $this->configWriter->write($this->config($request, $key));
            $configWritten = true;
            $this->lock->write($identity->uuid, $identity->installedAt);
            $this->token->remove(); // The web installer's one-time token, whichever installer ran.

            $audit->record('system.installed', 'installation', $identity->uuid, ['schema_version' => $schemaVersion, 'environment' => $request->environment->value]);
            $audit->record('user.created', 'user', $admin->uuid, ['email' => $admin->email, 'roles' => [SystemRoles::SUPER_ADMIN], 'status' => 'active']);
        } catch (\Throwable $e) {
            $this->rollBack($connection, $configWritten, $e);

            throw new InstallationFailedException('Installation failed and was rolled back: ' . self::safeReason($e), 0, $e);
        }

        $this->logger->notice('CMS installed: installation {uuid}, schema {schema}.', ['uuid' => $identity->uuid, 'schema' => $schemaVersion]);

        return new InstallResult($identity, $applied, $admin->email, $admin->uuid, $request->starterPack);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(InstallRequest $request, AppKey $key): array
    {
        $db = $request->database;

        return [
            'app' => [
                'name' => $request->siteName,
                'env' => $request->environment->value,
                'debug' => false,
                'url' => $request->baseUrl,
                'key' => $key->toString(),
                'previous_keys' => [],
            ],
            'database' => [
                'host' => $db->host,
                'port' => $db->port,
                'database' => $db->database,
                'username' => $db->username,
                'password' => $db->password,
                'prefix' => $db->prefix,
            ],
        ];
    }

    private function rollBack(Connection $connection, bool $configWritten, \Throwable $cause): void
    {
        $this->logger->error('Installation failed; rolling back.', ['exception' => $cause]);
        try {
            $this->inspector->dropPrefixedTables($connection);
        } catch (\Throwable $e) {
            $this->logger->error('Rollback could not drop the installation tables.', ['exception' => $e]);
        }
        try {
            $this->lock->remove();
            // Remove only a file this run wrote; a pre-existing config/app.php is left alone.
            if ($configWritten) {
                $this->configWriter->remove();
            }
        } catch (\Throwable $e) {
            $this->logger->error('Rollback could not remove config/app.php or the lock file.', ['exception' => $e]);
        }
    }

    private static function safeReason(\Throwable $e): string
    {
        return $e instanceof \PDOException || $e instanceof DatabaseException ? 'a database error occurred (see storage/logs).' : $e->getMessage();
    }
}
