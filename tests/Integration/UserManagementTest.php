<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Auth\Command\RbacSyncCommand;
use Cms\Auth\Command\UserCreateCommand;
use Cms\Auth\Command\UserInviteCommand;
use Cms\Auth\Command\UserListCommand;
use Cms\Auth\Command\UserUpdateCommand;
use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\Rbac\RbacSynchronizer;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\Rbac\UserPolicy;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserService;
use Cms\Console\ConsoleKernel;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Row;
use Cms\Foundation\Config\Config;
use Cms\Install\Command\KeyRotateCommand;
use Cms\Install\ConfigWriter;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use Cms\Tests\Support\AuthTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * RBAC, user policies and the user:* / rbac:sync commands.
 */
#[CoversClass(UserService::class)]
#[CoversClass(UserPolicy::class)]
#[CoversClass(RbacAuthorizer::class)]
#[CoversClass(RbacSynchronizer::class)]
final class UserManagementTest extends AuthTestCase
{
    public function testRbacSyncIsIdempotentAndNeverChangesExistingGrants(): void
    {
        $roles = $this->db->table('roles')->count();
        self::assertSame(6, $roles);
        $editorId = $this->db->table('roles')->where('slug', SystemRoles::EDITOR)->value('id');
        $adminAccess = $this->db->table('permissions')->where('key', 'admin.access')->value('id');
        $this->db->table('role_permissions')->where('role_id', $editorId)->where('permission_id', $adminAccess)->delete();

        $result = $this->app->make(RbacSynchronizer::class)->sync();
        self::assertSame([], $result['roles_created']);
        self::assertSame([], $result['permissions_created']);
        self::assertFalse($this->db->table('role_permissions')->where('role_id', $editorId)->where('permission_id', $adminAccess)->exists(), 'A revoked default stays revoked');
        self::assertTrue((bool) $this->db->table('roles')->where('slug', SystemRoles::SUPER_ADMIN)->value('requires_2fa'));
    }

    public function testUsersHoldTheirRolesPermissionsAndSuperAdminsHoldAll(): void
    {
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $super = $this->createUser('super@example.test', [SystemRoles::SUPER_ADMIN]);
        $suspended = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->app->make(UserRepository::class)->update($suspended->id, ['status' => 'suspended']);
        $authorizer = $this->app->make(RbacAuthorizer::class);

        self::assertTrue($this->as($editor, static fn(): bool => $authorizer->isAllowed('admin.access')));
        self::assertFalse($this->as($editor, static fn(): bool => $authorizer->isAllowed('users.manage')));
        self::assertTrue($this->as($super, static fn(): bool => $authorizer->isAllowed('system.identity.manage')));
        self::assertTrue($this->as($super, static fn(): bool => $authorizer->isAllowed('anything.defined.later')));
        self::assertFalse($this->as($suspended, static fn(): bool => $authorizer->isAllowed('admin.access')), 'Suspended users hold nothing');
        self::assertFalse($authorizer->isAllowed('admin.access'), 'Anonymous holds nothing');
    }

    public function testUserPoliciesProtectSuperAdministratorsAndSelf(): void
    {
        $super = $this->createUser('super@example.test', [SystemRoles::SUPER_ADMIN]);
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $service = $this->app->make(UserService::class);

        $this->assertRefused('users.error.not_self', fn() => $this->as($admin, static fn() => $service->setRoles($admin->uuid, [SystemRoles::SUPER_ADMIN])));
        $this->assertRefused('users.error.super_admin_only', fn() => $this->as($admin, static fn() => $service->setRoles($editor->uuid, [SystemRoles::SUPER_ADMIN])));
        $this->assertRefused('users.error.super_admin_only', fn() => $this->as($admin, static fn() => $service->suspend($super->uuid)));
        $this->assertRefused('users.error.super_admin_only', fn() => $this->as($admin, static fn() => $service->create('new@example.test', 'New', null, [SystemRoles::SUPER_ADMIN])));
        $this->assertRefused('users.error.last_super_admin', fn() => $this->as(Actor::system(), static fn() => $service->setRoles($super->uuid, [SystemRoles::EDITOR])));
        $this->assertRefused('users.error.last_super_admin', fn() => $this->as(Actor::system(), static fn() => $service->suspend($super->uuid)));

        $this->as($admin, static fn() => $service->setRoles($editor->uuid, [SystemRoles::AUTHOR]));
        self::assertSame([SystemRoles::AUTHOR], $this->app->make(UserRepository::class)->roleSlugs($editor->id));

        try {
            $this->as($editor, static fn() => $service->unlock($admin->uuid));
            self::fail('An author cannot manage users');
        } catch (AuthorizationException $e) {
            self::assertSame('users.manage', $e->permission);
        }

        $actions = array_map(static fn(array $r): string => Row::string($r, 'action'), $this->db->table('audit_log')->select('action')->get());
        self::assertSame(['user.roles_changed'], $actions, 'Refused changes leave no trace but a successful one is audited');
    }

    public function testUserCommands(): void
    {
        putenv('CMS_TEST_USER_PASSWORD=' . self::PASSWORD);
        $create = $this->command(UserCreateCommand::class);
        self::assertSame(0, $create->execute(['email' => 'Ops@Example.test', '--name' => 'Ops', '--role' => ['super_admin'], '--password-env' => 'CMS_TEST_USER_PASSWORD']), $create->getDisplay());
        self::assertSame(2, $create->execute(['email' => 'ops@example.test', '--password-env' => 'CMS_TEST_USER_PASSWORD']), 'Duplicate email');
        self::assertStringContainsString('email: An account with this email address already exists.', $create->getDisplay());
        putenv('CMS_TEST_USER_PASSWORD=short');
        self::assertSame(2, $create->execute(['email' => 'weak@example.test', '--password-env' => 'CMS_TEST_USER_PASSWORD']));
        self::assertStringContainsString('password: Use at least 12 characters.', $create->getDisplay());
        putenv('CMS_TEST_USER_PASSWORD');
        self::assertSame(2, $create->execute(['email' => 'x@example.test'], ['interactive' => false]), 'No password source');

        $invite = $this->command(UserInviteCommand::class);
        self::assertSame(0, $invite->execute(['email' => 'editor@example.test', '--role' => ['editor'], '--show-link' => true]));
        self::assertMatchesRegularExpression('#http://localhost/invite/[a-f0-9]{64}#', $invite->getDisplay());

        $update = $this->command(UserUpdateCommand::class);
        self::assertSame(0, $update->execute(['user' => 'editor@example.test', '--role' => ['author,viewer']]), $update->getDisplay());
        self::assertSame(2, $update->execute(['user' => 'ops@example.test', '--suspend' => true]), 'The last Super Administrator');
        self::assertSame(2, $update->execute(['user' => 'editor@example.test', '--activate' => true]), 'Invitation pending');
        self::assertSame(0, $update->execute(['user' => 'ops@example.test', '--unlock' => true]));

        $list = $this->command(UserListCommand::class);
        self::assertSame(0, $list->execute([]));
        self::assertStringContainsString('author, viewer', $list->getDisplay());
        self::assertStringContainsString('invited', $list->getDisplay());

        $sync = $this->command(RbacSyncCommand::class);
        self::assertSame(0, $sync->execute([]));
        self::assertStringContainsString('Permissions created: none', $sync->getDisplay());
    }

    public function testKeyRotationReEncryptsTwoFactorSecrets(): void
    {
        $user = $this->createUser('admin@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $config = $this->app->make(ConfigWriter::class);
        $config->write(['app' => ['key' => $this->app->make(Config::class)->string('app.key'), 'previous_keys' => []]]);
        $before = Row::string($this->db->table('users')->where('id', $user->id)->first() ?? [], 'two_factor_secret_enc');

        $rotate = $this->command(KeyRotateCommand::class);
        self::assertSame(0, $rotate->execute([]), $rotate->getDisplay());
        self::assertStringContainsString('Re-encrypted two-factor secrets and recovery codes: 2.', $rotate->getDisplay());

        $written = $config->read();
        $app = is_array($written['app'] ?? null) ? $written['app'] : [];
        $newKey = AppKey::fromString(is_string($app['key'] ?? null) ? $app['key'] : '');
        $after = Row::string($this->db->table('users')->where('id', $user->id)->first() ?? [], 'two_factor_secret_enc');
        self::assertNotSame($before, $after);
        self::assertSame(self::totpSecret(), (new Encrypter(new Keyring($newKey)))->decrypt($after), 'Readable with the new key alone');
        self::assertTrue($this->db->table('audit_log')->where('action', 'system.key_rotated')->exists());
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function as(User|Actor $actor, callable $callback): mixed
    {
        $this->app->make(RbacAuthorizer::class)->forget();

        return $this->app->make(ActorContext::class)->runAs($actor instanceof User ? Actor::user($actor->uuid, $actor->email) : $actor, $callback);
    }

    private function assertRefused(string $error, callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected ' . $error);
        } catch (ValidationException $e) {
            self::assertContains($error, $e->errors);
        }
    }

    /**
     * @param class-string<\Symfony\Component\Console\Command\Command> $class
     */
    private function command(string $class): CommandTester
    {
        return new CommandTester($this->app->make(ConsoleKernel::class)->command($class));
    }
}
