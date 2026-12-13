<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Console\ConsoleKernel;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Site\SiteContextResolverInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Application;
use Cms\Http\HttpKernel;
use Cms\Install\Command\IdentityShowCommand;
use Cms\Install\Command\InstallCommand;
use Cms\Install\Command\KeyRotateCommand;
use Cms\Install\InstallationFailedException;
use Cms\Install\InstallationState;
use Cms\Install\Installer;
use Cms\Install\InstallRequest;
use Cms\Install\InstallState;
use Cms\Platform\Identity\CloneStatus;
use Cms\Platform\Identity\IdentityService;
use Cms\Security\ActorContext;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Cms\Tests\Support\DatabaseTestCase;
use Cms\Tests\Support\TestApplication;
use Cms\Tests\Support\TestClient;
use Cms\Tests\Support\ThemeFixtures;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Phase 3 exit criteria: fresh installs via web and CLI, installer unreachable
 * afterwards, identity, settings and rollback on failure.
 */
#[CoversClass(Installer::class)]
#[CoversClass(InstallationState::class)]
#[CoversClass(IdentityService::class)]
#[CoversClass(SettingsService::class)]
final class InstallationTest extends DatabaseTestCase
{
    private const string ADMIN_PASSWORD = 'quiet lantern orchard 42';

    private string $siteRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteRoot = TestApplication::temporarySiteRoot();
    }

    public function testFreshInstallThroughTheWebInstaller(): void
    {
        $client = new TestClient($this->app());
        self::assertSame(200, $client->get('http://portal.test/install')->getStatusCode());
        $tokenFile = $this->siteRoot . '/storage/install-token.txt';
        self::assertFileExists($tokenFile);
        $response = $client->post('http://portal.test/install', ['install_token' => $this->installToken()] + $this->input());

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFileDoesNotExist($tokenFile, 'The one-time token is removed after installing');
        self::assertStringContainsString('SHA256:', (string) $response->getBody());
        self::assertFileExists($this->siteRoot . '/config/app.php');
        self::assertSame('600', substr(sprintf('%o', fileperms($this->siteRoot . '/config/app.php')), -3));
        self::assertFileExists($this->siteRoot . '/storage/installed.lock');

        // A fresh application now runs as the installed site, reading its settings.
        $installed = TestApplication::create([], $this->siteRoot, installed: false);
        $site = $installed->make(SiteContextResolverInterface::class)->resolve();
        self::assertSame('بوابة الوزارة', $site->name);
        self::assertSame(['ar', 'en'], $site->languages);
        self::assertSame('Asia/Riyadh', $site->timezone);
        self::assertNotNull($site->installationId);

        $kernel = $installed->make(HttpKernel::class);
        self::assertSame(404, $kernel->handle(new ServerRequest('GET', '/install'))->getStatusCode(), 'The installer is closed');
        self::assertSame(200, $kernel->handle(new ServerRequest('GET', '/'))->getStatusCode());
    }

    public function testFreshInstallThroughTheCliWithSecretsFromTheEnvironment(): void
    {
        $config = $this->db->config();
        putenv('CMS_TEST_INSTALL_PASSWORD=' . $config->password);
        putenv('CMS_TEST_ADMIN_PASSWORD=' . self::ADMIN_PASSWORD);
        $file = $this->siteRoot . '/site.json';
        file_put_contents($file, json_encode([
            'database' => ['host' => $config->host, 'port' => $config->port, 'name' => $config->database, 'user' => $config->username, 'password_env' => 'CMS_TEST_INSTALL_PASSWORD', 'prefix' => $config->prefix],
            'site' => ['name' => 'Ministry Portal', 'base_url' => 'https://portal.example.gov', 'default_language' => 'en', 'languages' => ['en', 'ar'], 'timezone' => 'UTC', 'environment' => 'production'],
            'admin' => ['email' => 'ops@example.gov', 'name' => 'Operations', 'password_env' => 'CMS_TEST_ADMIN_PASSWORD'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->siteRoot . '/storage/install-token.txt', str_repeat('ab', 32) . "\n"); // Left by an earlier visit to the web installer.

        $tester = new CommandTester($this->app()->make(ConsoleKernel::class)->command(InstallCommand::class));
        self::assertSame(0, $tester->execute(['--config' => $file]), $tester->getDisplay());
        $result = json_decode($tester->getDisplay(), true);
        self::assertIsArray($result);
        self::assertIsString($result['installation_uuid'] ?? null);
        self::assertIsString($result['public_key_fingerprint'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $result['installation_uuid'], 'UUIDv7');
        self::assertStringStartsWith('SHA256:', $result['public_key_fingerprint']);
        self::assertFileDoesNotExist($this->siteRoot . '/storage/install-token.txt', 'The CLI also removes a leftover web token');
        self::assertSame(['email' => 'ops@example.gov'], array_intersect_key(is_array($result['administrator'] ?? null) ? $result['administrator'] : [], ['email' => true]));

        // Running it again is refused.
        $again = new CommandTester($this->app()->make(ConsoleKernel::class)->command(InstallCommand::class));
        self::assertSame(1, $again->execute(['--config' => $file, '--force' => true]));
        self::assertStringContainsString('already installed', $again->getDisplay());
        putenv('CMS_TEST_INSTALL_PASSWORD');
        putenv('CMS_TEST_ADMIN_PASSWORD');
    }

    public function testAStarterPackChosenInTheWebInstallerIsAppliedAfterwards(): void
    {
        ThemeFixtures::installDefault($this->siteRoot . '/extensions/themes');
        $this->copyPack('business');
        $client = new TestClient($this->app());
        $form = (string) $client->get('http://portal.test/install')->getBody();
        self::assertStringContainsString('General Business', $form);

        $response = $client->post('http://portal.test/install', ['install_token' => $this->installToken(), 'starter_pack' => 'business', 'starter_pack_sample' => '1'] + $this->input());
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('business', (string) $response->getBody());

        $installed = TestApplication::create([], $this->siteRoot, installed: false);
        $tester = new CommandTester($installed->make(ConsoleKernel::class)->console()->find('pack:apply'));
        self::assertSame(0, $tester->execute(['--pending' => true]), $tester->getDisplay());
        self::assertStringContainsString('Starter pack business applied.', $tester->getDisplay());

        $kernel = TestApplication::create([], $this->siteRoot, installed: false)->make(HttpKernel::class);
        $home = $kernel->handle(new ServerRequest('GET', '/'));
        self::assertSame(200, $home->getStatusCode());
        self::assertStringContainsString('نساعد عملاءنا بخدمات موثوقة وأسعار واضحة.', (string) $home->getBody(), 'The default language chosen in the installer (Arabic) is kept.');
    }

    public function testAnUnknownStarterPackIsRefusedBeforeAnythingIsInstalled(): void
    {
        $client = new TestClient($this->app());
        $client->get('http://portal.test/install');

        $response = $client->post('http://portal.test/install', ['install_token' => $this->installToken(), 'starter_pack' => 'no-such-pack'] + $this->input());

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('This starter pack cannot be used.', (string) $response->getBody());
        self::assertFileDoesNotExist($this->siteRoot . '/storage/installed.lock');
    }

    public function testCliRejectsPlaintextPasswordsAndUnsupportedSections(): void
    {
        $file = $this->siteRoot . '/site.json';
        $tester = new CommandTester($this->app()->make(ConsoleKernel::class)->command(InstallCommand::class));

        file_put_contents($file, json_encode(['database' => ['password' => 'x'], 'site' => []], JSON_THROW_ON_ERROR));
        self::assertSame(1, $tester->execute(['--config' => $file]));
        self::assertStringContainsString('password_env', $tester->getDisplay());

        file_put_contents($file, json_encode(['admin' => ['email' => 'a@b.c', 'password' => 'plain text']], JSON_THROW_ON_ERROR));
        self::assertSame(1, $tester->execute(['--config' => $file]));
        self::assertStringContainsString('admin.password_env', $tester->getDisplay());

        file_put_contents($file, json_encode(['starter_pack' => 'corporate'], JSON_THROW_ON_ERROR));
        self::assertSame(1, $tester->execute(['--config' => $file]));
        self::assertStringContainsString('"starter_pack" must be an object', $tester->getDisplay());
    }

    public function testANonEmptyPrefixIsRefused(): void
    {
        $this->db->statement('CREATE TABLE ' . $this->db->quoteTable('existing') . ' (id INT)');

        try {
            $this->app()->make(Installer::class)->install(InstallRequest::fromArray($this->input()));
            self::fail('Expected a validation error');
        } catch (ValidationException $e) {
            self::assertSame(['db_prefix' => 'install.db.not_empty'], $e->errors);
        }
        self::assertFileDoesNotExist($this->siteRoot . '/config/app.php');
    }

    public function testAFailedInstallationIsRolledBack(): void
    {
        // config/app.php as a directory makes the final config write fail.
        mkdir($this->siteRoot . '/config/app.php');
        $installer = $this->app()->make(Installer::class);

        try {
            $installer->install(InstallRequest::fromArray($this->input()));
            self::fail('Expected the installation to fail');
        } catch (InstallationFailedException $e) {
            self::assertStringContainsString('rolled back', $e->getMessage());
        }

        self::assertSame([], $this->db->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?', [str_replace('_', '\\_', $this->db->prefix()) . '%']));
        self::assertFileDoesNotExist($this->siteRoot . '/storage/installed.lock');
        self::assertDirectoryExists($this->siteRoot . '/config/app.php', 'Nothing the installer did not create is removed');
    }

    public function testIdentitySettingsAndOperatorCommandsOnAnInstalledSite(): void
    {
        $this->app()->make(Installer::class)->install(InstallRequest::fromArray($this->input()));
        $app = TestApplication::create([], $this->siteRoot, installed: false);

        // Identity: signatures, clone detection.
        $identity = $app->make(IdentityService::class);
        $signature = $identity->sign('payload');
        self::assertTrue($identity->verify('payload', $signature));
        self::assertFalse($identity->verify('payload2', $signature));
        $database = $this->db->config()->database;
        self::assertSame(CloneStatus::Original, $identity->cloneStatus('http://portal.test', $database));
        self::assertSame(CloneStatus::PossibleClone, $identity->cloneStatus('https://copy.example.com', $database));
        self::assertSame(CloneStatus::PossibleClone, $identity->cloneStatus('http://portal.test', $database . '_copy'));

        $console = $app->make(ConsoleKernel::class);
        $show = new CommandTester($console->command(IdentityShowCommand::class));
        self::assertSame(0, $show->execute([]));
        self::assertStringContainsString('"clone_status": "original"', $show->getDisplay());
        self::assertStringContainsString('"state": "community"', $show->getDisplay());

        // Key rotation re-encrypts the private key; the old key is kept for decryption only.
        $rotate = new CommandTester($console->command(KeyRotateCommand::class));
        self::assertSame(0, $rotate->execute([]), $rotate->getDisplay());
        self::assertStringContainsString('Re-encrypted installation private key: 1.', $rotate->getDisplay());
        $rotated = TestApplication::create([], $this->siteRoot, installed: false)->make(IdentityService::class);
        self::assertTrue($rotated->verify('payload', $rotated->sign('payload')));

        // Settings: validated writes, authorization required.
        $settings = $app->make(SettingsService::class);
        $actors = $app->make(ActorContext::class);
        try {
            $actors->set(Actor::anonymous());
            $settings->set(CoreSettings::SITE, 'name', 'Hijacked');
            self::fail('Anonymous actors may not change settings');
        } catch (AuthorizationException) {
        }
        $actors->set(Actor::system());
        $settings->set(CoreSettings::SITE, 'name', 'New name');
        self::assertSame('New name', $settings->get(CoreSettings::SITE, 'name'));
        $this->expectException(ValidationException::class);
        $settings->set(CoreSettings::SITE, 'timezone', 'Mars/Base');
    }

    public function testDeletingTheLockAloneDoesNotReopenTheInstaller(): void
    {
        $this->app()->make(Installer::class)->install(InstallRequest::fromArray($this->input()));
        unlink($this->siteRoot . '/storage/installed.lock');

        $app = TestApplication::create([], $this->siteRoot, installed: false);
        self::assertSame(InstallState::LockMissing, $app->make(InstallationState::class)->state());
        self::assertSame(503, $app->make(HttpKernel::class)->handle(new ServerRequest('GET', '/install'))->getStatusCode());
    }

    private function copyPack(string $slug): void
    {
        $source = dirname(__DIR__, 2) . '/extensions/starter-packs/' . $slug;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $target = $this->siteRoot . '/extensions/starter-packs/' . $slug . '/' . substr($file->getPathname(), strlen($source) + 1);
            $file->isDir() ? @mkdir($target, 0o775, true) : (is_dir(dirname($target)) || mkdir(dirname($target), 0o775, true)) && copy($file->getPathname(), $target);
        }
    }

    private function app(): Application
    {
        return TestApplication::create([], $this->siteRoot, installed: false);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(): array
    {
        $config = $this->db->config();

        return [
            'db_host' => $config->host, 'db_port' => (string) $config->port, 'db_name' => $config->database,
            'db_user' => $config->username, 'db_password' => $config->password, 'db_prefix' => $config->prefix,
            'site_name' => 'بوابة الوزارة', 'base_url' => 'http://portal.test', 'languages' => ['en', 'ar'],
            'default_language' => 'ar', 'timezone' => 'Asia/Riyadh', 'environment' => 'production',
            'admin_email' => 'admin@portal.test', 'admin_name' => 'مدير البوابة',
            'admin_password' => self::ADMIN_PASSWORD, 'admin_password_confirmation' => self::ADMIN_PASSWORD,
        ];
    }

    private function installToken(): string
    {
        return trim((string) file_get_contents($this->siteRoot . '/storage/install-token.txt'));
    }
}
