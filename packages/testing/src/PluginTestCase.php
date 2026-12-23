<?php

declare(strict_types=1);

namespace Cms\Testing;

use Cms\Auth\AuthenticationService;
use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\Rbac\RbacSynchronizer;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Content\ContentService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Mail\MailMessage;
use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Row;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Lifecycle\PluginManager;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Extension\Runtime\Services\PluginTables;
use Cms\Foundation\Application;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\Job\JobWorker;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\AppKey;
use Cms\Settings\SettingsRepository;
use Cms\Testing\Support\ArrayMailer;
use Cms\Testing\Support\TestApplication;
use Cms\Testing\Support\TestServicesProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests a plugin on a disposable installed site (ADR-037).
 *
 * Before each test the site is installed on the test database (a random
 * table prefix, so tests never meet), Arabic and English are enabled, and the
 * plugin is copied in, installed, activated with the capabilities it asks for
 * and booted. The clock is frozen at START and mail is kept in memory. After
 * the test every table and file of the site is removed.
 *
 * The database comes from the CMS_TEST_DB_HOST, CMS_TEST_DB_PORT,
 * CMS_TEST_DB_DATABASE, CMS_TEST_DB_USERNAME and CMS_TEST_DB_PASSWORD
 * environment variables; without them each test is skipped.
 *
 * The plugin under test is the one whose plugin.json is in the nearest
 * directory above the test file; override pluginDirectory() to choose another.
 * A plugin's tests use only this kit and the public plugin API.
 */
abstract class PluginTestCase extends TestCase
{
    /** The time the frozen clock starts at, in UTC. */
    public const string START = TestServicesProvider::START;

    /** Directories of a plugin that are not copied into the test site. */
    private const array SKIPPED = ['tests', 'vendor', 'node_modules', '.git', '.phpunit.cache'];

    private Application $app;
    private Connection $db;
    /** @var array<string, mixed> */
    private array $appConfig = [];
    private string $siteRoot = '';
    private string $slug = '';

    protected function setUp(): void
    {
        parent::setUp();
        $config = self::databaseConfig('k' . bin2hex(random_bytes(4)) . '_');
        if ($config === null) {
            self::markTestSkipped('Set the CMS_TEST_DB_* environment variables to run plugin tests.');
        }
        $this->db = new Connection($config);
        $this->appConfig = [
            'app' => ['key' => AppKey::generate()->toString(), 'url' => 'http://localhost'],
            'database' => [
                'host' => $config->host, 'port' => $config->port, 'database' => $config->database,
                'username' => $config->username, 'password' => $config->password, 'prefix' => $config->prefix,
            ],
        ];
        $this->siteRoot = TestApplication::temporarySiteRoot();
        $this->app = TestApplication::create($this->appConfig, $this->siteRoot, [TestServicesProvider::class]);
        $this->app->make(Migrator::class)->migrate();
        $this->app->make(RbacSynchronizer::class)->sync();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->app->make(LanguageRepository::class)->forget();

        $source = rtrim($this->pluginDirectory(), '/');
        $this->slug = PluginChecks::slug($source);
        if ($this->slug === '') {
            self::fail('The plugin\'s manifest is not valid: ' . implode('; ', PluginChecks::manifest($source)));
        }
        self::copyPlugin($source, $this->app->make(Paths::class)->extensions('plugins/' . $this->slug));
        $this->actingAs(null);
        $plugins = $this->app->make(PluginManager::class);
        $plugins->install($this->slug);
        $plugins->activate($this->slug);
        $this->reboot();
        $failures = $this->app->make(PluginRuntime::class)->provider()?->failures() ?? [];
        self::assertSame([], $failures, 'The plugin boots without errors.');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            self::dropTables($this->db);
            $this->db->disconnect();
        }
        if ($this->siteRoot !== '') {
            TestApplication::removeDirectory($this->siteRoot);
        }
        parent::tearDown();
    }

    /**
     * The directory of the plugin under test: by default the nearest
     * directory above the test file that holds a plugin.json.
     */
    protected function pluginDirectory(): string
    {
        $file = (new \ReflectionClass(static::class))->getFileName();
        $directory = $file === false ? '' : dirname($file);
        while ($directory !== '' && $directory !== dirname($directory)) {
            if (is_file($directory . '/plugin.json')) {
                return $directory;
            }
            $directory = dirname($directory);
        }
        self::fail('No plugin.json was found above ' . static::class . '; override pluginDirectory().');
    }

    /** The plugin's slug, from its manifest. */
    protected function slug(): string
    {
        return $this->slug;
    }

    /** The plugin's context, as its own code receives it. */
    protected function context(): PluginContext
    {
        return $this->app->make(PluginRuntime::class)->context($this->slug);
    }

    /**
     * Starts the next "request": a new application on the same site and
     * database, with plugins loaded and booted again. Acts as the system.
     */
    protected function reboot(): void
    {
        $this->app = TestApplication::create($this->appConfig, $this->siteRoot, [TestServicesProvider::class]);
        $this->actingAs(null);
        $this->app->boot();
    }

    /** A new HTTP client with no cookies, as an anonymous visitor. */
    protected function client(): TestClient
    {
        return new TestClient($this->app);
    }

    /**
     * Creates an active user with the given roles (such as administrator,
     * editor, author or contributor), with the password TestUser::PASSWORD.
     */
    protected function createUser(string $email, string ...$roles): TestUser
    {
        $users = $this->app->make(UserRepository::class);
        $name = ucfirst(explode('@', $email)[0]);
        $user = $users->create($email, $name, $this->app->make(PasswordHasher::class)->hash(TestUser::PASSWORD), UserStatus::Active, 'en');
        $users->setRoles($user->id, array_values($roles));
        $this->app->make(RbacAuthorizer::class)->forget();

        return new TestUser($user->uuid, $email, $name, array_values($roles));
    }

    /**
     * Signs $user in on $client (a new client when none is given), as a
     * completed sign-in with a fresh password confirmation would, and returns it.
     */
    protected function signIn(TestUser $user, ?TestClient $client = null): TestClient
    {
        $client ??= $this->client();
        $record = $this->app->make(UserRepository::class)->findByUuid($user->uuid) ?? throw new \LogicException('Unknown test user.');
        $now = $this->now()->getTimestamp();
        $client->startSession([
            AuthenticationService::SESSION_USER => $record->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $record->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $now,
        ]);

        return $client;
    }

    /**
     * Makes direct service calls run as $user, or as the system when null.
     * HTTP requests always run as their signed-in user.
     */
    protected function actingAs(?TestUser $user): void
    {
        $this->app->make(ActorContext::class)->set($user === null ? Actor::system('test') : Actor::user($user->uuid));
        $this->app->make(RbacAuthorizer::class)->forget();
    }

    /**
     * Creates a content item through the core's services and returns its UUID.
     *
     * @param array<string, mixed> $input more fields, as the content API takes them (slug, excerpt, blocks, fields …)
     */
    protected function createItem(string $type, string $title, string $language = 'en', array $input = [], bool $published = false): string
    {
        $item = $this->app->make(ContentService::class)->create($type, $language, ['title' => $title] + $input);
        if ($published) {
            $item = $this->app->make(WorkflowService::class)->apply($item->uuid, 'publish');
        }

        return $item->uuid;
    }

    /** The frozen time, in UTC. */
    protected function now(): \DateTimeImmutable
    {
        return $this->app->make(FrozenClock::class)->now();
    }

    /**
     * Moves the frozen clock, for example travel('+2 days').
     */
    protected function travel(string $modifier): void
    {
        $this->app->make(FrozenClock::class)->advance($modifier);
    }

    /**
     * Every message sent so far in this application, oldest first.
     *
     * @return list<MailMessage>
     */
    protected function sentMail(): array
    {
        return $this->app->make(ArrayMailer::class)->sent;
    }

    /**
     * Runs one of the plugin's scheduled tasks now, by the name given to
     * PluginRegistrar::task(), fails the test if it fails, and returns its summary.
     */
    protected function runTask(string $name): string
    {
        $key = 'plugin.' . $this->slug . '.' . $name;
        $this->actingAs(null);
        $results = $this->app->make(Scheduler::class)->run(30, TaskRun::CRON, [$key]);
        self::assertNotNull($results, 'The scheduler was free to run.');
        $run = $results[$key] ?? null;
        self::assertNotNull($run, sprintf('The plugin has a task "%s".', $name));
        self::assertSame('succeeded', $run['status'], (string) $run['error']);

        return (string) $run['summary'];
    }

    /**
     * Runs queued jobs until none is due (at most $max) and returns how many ran.
     */
    protected function runJobs(int $max = 100): int
    {
        $queue = $this->app->make(JobQueue::class);
        $worker = $this->app->make(JobWorker::class);
        $ran = 0;
        while ($ran < $max && ($job = $queue->reserve()) !== null) {
            $worker->runJob($job);
            $ran++;
        }

        return $ran;
    }

    /**
     * Audit entries with this action, oldest first.
     *
     * @return list<array{actor_type: string, actor_id: ?string, subject_type: ?string, subject_id: ?string, context: array<string, mixed>}>
     */
    protected function auditEntries(string $action): array
    {
        $entries = [];
        foreach ($this->db->table('audit_log')->where('action', $action)->orderBy('id')->get() as $row) {
            $context = json_decode(Row::string($row, 'context'), true);
            $entries[] = [
                'actor_type' => Row::string($row, 'actor_type'),
                'actor_id' => Row::nullableString($row, 'actor_id'),
                'subject_type' => Row::nullableString($row, 'subject_type'),
                'subject_id' => Row::nullableString($row, 'subject_id'),
                'context' => self::stringKeys($context),
            ];
        }

        return $entries;
    }

    /**
     * Asserts that an audit entry with this action was recorded, with every
     * key and value of $context in its context.
     *
     * @param array<string, mixed> $context
     */
    protected function assertAudited(string $action, array $context = []): void
    {
        foreach ($this->auditEntries($action) as $entry) {
            if (array_intersect_key($entry['context'], $context) == $context) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        self::fail(sprintf('No audit entry "%s" with the context %s.', $action, json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }

    /**
     * Asserts that a message was sent to $address, with $subject in its
     * subject when given.
     */
    protected function assertMailSent(string $address, ?string $subject = null): void
    {
        foreach ($this->sentMail() as $message) {
            if ($message->to === $address && ($subject === null || str_contains($message->subject, $subject))) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        self::fail(sprintf('No message was sent to %s%s.', $address, $subject === null ? '' : ' with "' . $subject . '" in its subject'));
    }

    /** Asserts the response's status code, showing the start of the body when it differs. */
    protected static function assertStatus(int $expected, ResponseInterface $response): void
    {
        self::assertSame($expected, $response->getStatusCode(), mb_substr(strip_tags((string) $response->getBody()), 0, 500));
    }

    /** Asserts that the response refuses the request (403). */
    protected static function assertForbidden(ResponseInterface $response): void
    {
        self::assertStatus(403, $response);
    }

    /** Asserts that the response redirects to $path (a path, or a full URL on this site). */
    protected static function assertRedirectsTo(string $path, ResponseInterface $response): void
    {
        self::assertContains($response->getStatusCode(), [301, 302, 303, 307, 308], 'The response redirects.');
        $location = $response->getHeaderLine('Location');
        self::assertSame($path, str_starts_with($path, 'http') ? $location : (parse_url($location, PHP_URL_PATH) ?? '') . (($query = parse_url($location, PHP_URL_QUERY)) !== null && $query !== false ? '?' . $query : ''));
    }

    /** Asserts that the page's text, with markup removed and entities decoded, contains $text. */
    protected static function assertSeeText(string $text, ResponseInterface $response): void
    {
        $body = html_entity_decode(strip_tags((string) $response->getBody()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString($text, (string) preg_replace('/\s+/u', ' ', $body));
    }

    /**
     * The plugin contract (PLUGIN_DEVELOPMENT.md §8): the manifest is valid,
     * only the public API is used, English and Arabic have the same keys, the
     * plugin booted without errors, and uninstalling it without keeping its
     * data leaves no tables, migrations, permissions, settings, private files
     * or published assets. It uninstalls the plugin, so call it last.
     */
    protected function assertPluginContract(): void
    {
        $source = rtrim($this->pluginDirectory(), '/');
        self::assertSame([], PluginChecks::manifest($source), 'The manifest is valid.');
        self::assertSame([], PluginChecks::apiUsage($source), 'Only the public API is used.');
        self::assertSame([], PluginChecks::translations($source), 'English and Arabic have the same keys.');

        $this->client()->get('/');
        $runtime = $this->app->make(PluginRuntime::class);
        self::assertSame([], $runtime->provider()?->failures() ?? [], 'The plugin boots without errors.');
        self::assertSame(0, $runtime->errorCount($this->slug), 'The plugin\'s handlers raised no errors.');

        $this->actingAs(null);
        $plugins = $this->app->make(PluginManager::class);
        $plugins->deactivate($this->slug);
        $plugins->uninstall($this->slug, false);
        $prefix = $this->db->prefix() . PluginTables::prefix($this->slug);
        $tables = $this->db->select('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?', [str_replace('_', '\\_', $prefix) . '%']);
        self::assertSame([], $tables, 'No tables are left.');
        self::assertSame(0, $this->db->table('permissions')->where('source', 'plugin:' . $this->slug)->count(), 'No permissions are left.');
        self::assertSame(0, $this->db->table('migrations')->where('source', 'plugin:' . $this->slug)->count(), 'No migrations are left.');
        self::assertSame(0, $this->db->table('settings')->where('namespace', 'plugin.' . $this->slug)->count(), 'No settings are left.');
        self::assertFalse($this->app->make(SettingsRepository::class)->find('plugin.' . $this->slug, 'heading')['found']);
        $paths = $this->app->make(Paths::class);
        self::assertDirectoryDoesNotExist($paths->storage('private/plugins/' . $this->slug), 'No private files are left.');
        self::assertDirectoryDoesNotExist($paths->public('assets/ext/plugin-' . $this->slug), 'No published assets are left.');
    }

    private static function databaseConfig(string $prefix): ?DatabaseConfig
    {
        $host = getenv('CMS_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            return null;
        }

        return new DatabaseConfig(
            host: $host,
            port: (int) (getenv('CMS_TEST_DB_PORT') ?: 3306),
            database: (string) (getenv('CMS_TEST_DB_DATABASE') ?: 'cms_test'),
            username: (string) (getenv('CMS_TEST_DB_USERNAME') ?: 'root'),
            password: (string) (getenv('CMS_TEST_DB_PASSWORD') ?: ''),
            prefix: $prefix,
        );
    }

    private static function dropTables(Connection $db): void
    {
        $tables = $db->select(
            'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
            [str_replace('_', '\\_', $db->prefix()) . '%'],
        );
        if ($tables === []) {
            return;
        }
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $row) {
            $db->statement('DROP TABLE IF EXISTS `' . str_replace('`', '', Row::string($row, 't')) . '`');
        }
        $db->statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    private static function copyPlugin(string $source, string $target): void
    {
        TestApplication::removeDirectory($target);
        mkdir($target, 0o777, true);
        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..' || in_array($name, self::SKIPPED, true)) {
                continue;
            }
            self::copy($source . '/' . $name, $target . '/' . $name);
        }
    }

    private static function copy(string $source, string $target): void
    {
        if (is_link($source)) {
            return;
        }
        if (!is_dir($source)) {
            copy($source, $target);

            return;
        }
        mkdir($target, 0o777, true);
        foreach (scandir($source) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::copy($source . '/' . $name, $target . '/' . $name);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeys(mixed $value): array
    {
        $result = [];
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $result[(string) $key] = $item;
            }
        }

        return $result;
    }
}
