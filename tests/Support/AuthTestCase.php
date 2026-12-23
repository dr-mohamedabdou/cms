<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Testing\Support\TestApplication;
use Cms\Testing\Support\ArrayMailer;
use Cms\Testing\Support\TestServicesProvider;
use Cms\Testing\TestClient;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Rbac\RbacSynchronizer;
use Cms\Auth\Totp\Totp;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Database\Migrations\Migrator;
use Cms\Foundation\Application;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\Encrypter;

/**
 * An installed site on a real database, with migrations and RBAC applied,
 * a movable clock and an in-memory mailer.
 */
abstract class AuthTestCase extends DatabaseTestCase
{
    protected const string PASSWORD = 'quiet lantern orchard 42';

    protected Application $app;

    /** @var array<string, mixed> */
    protected array $appConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $config = $this->db->config();
        $this->appConfig = [
            'app' => ['key' => AppKey::generate()->toString(), 'url' => 'http://localhost'],
            'database' => [
                'host' => $config->host, 'port' => $config->port, 'database' => $config->database,
                'username' => $config->username, 'password' => $config->password, 'prefix' => $config->prefix,
            ],
        ];
        $this->app = TestApplication::create($this->appConfig, null, [TestServicesProvider::class]);
        $this->app->make(Migrator::class)->migrate();
        $this->app->make(RbacSynchronizer::class)->sync();
    }

    /**
     * Starts a new application on the same site root and database, as the
     * next request would (plugins are loaded when an application starts).
     *
     * @param array<string, mixed> $config overrides for this application only
     */
    protected function reboot(array $config = []): void
    {
        $siteRoot = dirname($this->app->paths->storage());
        $merged = $this->appConfig;
        foreach ($config as $key => $value) {
            $merged[$key] = is_array($value) && is_array($merged[$key] ?? null) ? array_replace_recursive($merged[$key], $value) : $value;
        }
        $this->app = TestApplication::create($merged, $siteRoot, [TestServicesProvider::class]);
    }

    protected function clock(): FrozenClock
    {
        return $this->app->make(FrozenClock::class);
    }

    protected function mailer(): ArrayMailer
    {
        return $this->app->make(ArrayMailer::class);
    }

    /**
     * @param list<string> $roles
     */
    protected function createUser(string $email, array $roles = [], bool $twoFactor = false, UserStatus $status = UserStatus::Active): User
    {
        $users = $this->app->make(UserRepository::class);
        $user = $users->create($email, ucfirst(explode('@', $email)[0]), $this->app->make(PasswordHasher::class)->hash(self::PASSWORD), $status, 'en');
        $users->setRoles($user->id, $roles);
        if ($twoFactor) {
            $users->update($user->id, [
                'two_factor_secret_enc' => $this->app->make(Encrypter::class)->encrypt(self::totpSecret()),
                'two_factor_recovery_enc' => $this->app->make(Encrypter::class)->encrypt('[]'),
                'two_factor_enabled_at' => '2026-12-01 00:00:00.000000',
            ]);
        }

        return $users->findById($user->id) ?? throw new \LogicException('User not found.');
    }

    /**
     * Signs the client in as $user by writing an authenticated session, as a
     * completed sign-in would (sudo mode included).
     */
    protected function signIn(TestClient $client, User $user): string
    {
        $now = $this->clock()->now()->getTimestamp();

        return $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $now,
        ]);
    }

    protected function client(): TestClient
    {
        return new TestClient($this->app);
    }

    protected static function totpSecret(): string
    {
        return '12345678901234567890';
    }

    protected function currentCode(): string
    {
        return Totp::code(self::totpSecret(), Totp::step($this->clock()->now()->getTimestamp()));
    }
}
