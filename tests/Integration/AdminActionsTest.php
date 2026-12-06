<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Admin\Http\AccountController;
use Cms\Admin\Http\LanguageController;
use Cms\Admin\Http\NotificationController;
use Cms\Admin\Http\RoleController;
use Cms\Admin\Http\UserController;
use Cms\Auth\AccountService;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\Rbac\RoleService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\I18n\LanguageRepository;
use Cms\I18n\LanguageService;
use Cms\Notification\DatabaseNotifier;
use Cms\Notification\NotificationRepository;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * What the admin screens do: roles (with sudo and anti-escalation), languages,
 * invitations, the user's own account and notifications.
 */
#[CoversClass(RoleController::class)]
#[CoversClass(RoleService::class)]
#[CoversClass(LanguageController::class)]
#[CoversClass(LanguageService::class)]
#[CoversClass(UserController::class)]
#[CoversClass(AccountController::class)]
#[CoversClass(AccountService::class)]
#[CoversClass(NotificationController::class)]
#[CoversClass(DatabaseNotifier::class)]
final class AdminActionsTest extends AuthTestCase
{
    public function testSuperAdminCreatesEditsAndDeletesARole(): void
    {
        $client = $this->signedIn($this->createUser('root@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true));

        $response = $client->post('/admin/roles', ['slug' => 'Bad Slug', 'name' => ['en' => ''], 'permissions' => ['users.view']]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Use 2 to 64 lowercase letters', (string) $response->getBody());

        $response = $client->post('/admin/roles', [
            'slug' => 'reviewer', 'name' => ['en' => 'Reviewer', 'ar' => 'مراجع'], 'description' => ['en' => 'Reads the audit log'],
            'requires_2fa' => '1', 'permissions' => ['admin.access', 'audit.read'],
        ]);
        self::assertSame('/admin/roles/reviewer', $response->getHeaderLine('Location'));
        $role = $this->app->make(RoleRepository::class)->find('reviewer');
        self::assertNotNull($role);
        self::assertSame(['admin.access', 'audit.read'], $role->permissions);
        self::assertTrue($role->requiresTwoFactor);
        self::assertSame('مراجع', $role->label('ar'));

        $client->post('/admin/roles/reviewer', ['name' => ['en' => 'Auditor'], 'permissions' => ['admin.access']]);
        $role = $this->app->make(RoleRepository::class)->find('reviewer');
        self::assertSame(['admin.access'], $role?->permissions);
        self::assertSame('Auditor', $role->label('en'));
        self::assertFalse($role->requiresTwoFactor);

        $response = $client->post('/admin/roles/editor/delete');
        self::assertSame(422, $response->getStatusCode(), 'Built-in roles cannot be deleted');
        $response = $client->post('/admin/roles/super_admin', ['permissions' => []]);
        self::assertSame(422, $response->getStatusCode());

        $client->post('/admin/roles/reviewer/delete');
        self::assertNull($this->app->make(RoleRepository::class)->find('reviewer'));
        self::assertSame(['role.created', 'role.deleted', 'role.updated'], array_column($this->db->table('audit_log')->where('action', 'LIKE', 'role.%')->orderBy('action')->get(), 'action'));
    }

    public function testDangerousActionsNeedARecentPassword(): void
    {
        $user = $this->createUser('root@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $target = $this->createUser('target@example.test', [SystemRoles::EDITOR], twoFactor: true);
        $client = $this->client();
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $this->clock()->now()->getTimestamp(),
        ]);
        $requests = [
            ['/admin/roles', ['slug' => 'reviewer', 'name' => ['en' => 'Reviewer'], 'permissions' => []], '/admin/roles/new'],
            ['/admin/roles/editor', ['permissions' => []], '/admin/roles/editor'],
            ['/admin/roles/editor/delete', [], '/admin/roles/editor'],
            ['/admin/users/' . $target->uuid . '/roles', ['roles' => [SystemRoles::ADMINISTRATOR]], '/admin/users/' . $target->uuid],
            ['/admin/users/' . $target->uuid . '/suspend', [], '/admin/users/' . $target->uuid],
            ['/admin/users/' . $target->uuid . '/reset-2fa', [], '/admin/users/' . $target->uuid],
            ['/admin/users/invite', ['email' => 'x@example.test', 'display_name' => 'X', 'admin_locale' => 'en', 'roles' => [SystemRoles::EDITOR]], '/admin/users/invite'],
            ['/account/password', ['password' => 'violet harbour engine 77', 'password_confirmation' => 'violet harbour engine 77'], '/account'],
        ];
        foreach ($requests as [$path, $body, $return]) {
            $response = $client->post($path, $body);
            self::assertSame('/sudo?next=' . rawurlencode($return), $response->getHeaderLine('Location'), $path);
        }

        self::assertNull($this->app->make(RoleRepository::class)->find('reviewer'));
        $stored = $this->app->make(UserRepository::class)->findById($target->id);
        self::assertSame(UserStatus::Active, $stored?->status);
        self::assertTrue($stored->hasTwoFactor());
        self::assertNull($this->app->make(UserRepository::class)->findByEmail('x@example.test'));
        self::assertSame(0, $this->db->table('audit_log')->where('action', 'LIKE', 'role.%')->count());
    }

    public function testRoleManagersCannotGrantOrDropPermissionsTheyDoNotHold(): void
    {
        $roles = $this->app->make(RoleRepository::class);
        $roles->create('role_manager', ['en' => 'Role manager'], [], false, ['admin.access', 'roles.manage', 'users.view']);
        $roles->create('team', ['en' => 'Team'], [], false, ['admin.access', 'audit.read']);
        $client = $this->signedIn($this->createUser('manager@example.test', ['role_manager']));

        $response = $client->post('/admin/roles', ['slug' => 'escalate', 'name' => ['en' => 'Escalate'], 'permissions' => ['users.manage']]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('You can only grant or remove permissions that you hold yourself.', (string) $response->getBody());
        self::assertNull($roles->find('escalate'));

        $html = (string) $client->get('/admin/roles/team')->getBody();
        self::assertMatchesRegularExpression('/value="audit.read"[^>]*checked disabled/', $html, 'Unheld permissions are shown but locked');

        // Regression: disabled checkboxes are not submitted, so saving must keep audit.read.
        $response = $client->post('/admin/roles/team', ['name' => ['en' => 'Team'], 'permissions' => ['admin.access', 'users.view']]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(['admin.access', 'audit.read', 'users.view'], $roles->find('team')?->permissions);

        // A forged request cannot drop it either.
        $roles->create('other', ['en' => 'Other'], [], false, ['audit.read']);
        $response = $client->post('/admin/roles/other/delete');
        self::assertSame(422, $response->getStatusCode());
        self::assertNotNull($roles->find('other'));
    }

    public function testLanguagesAreAddedEnabledMadeDefaultButNeverLeftWithoutADefault(): void
    {
        $client = $this->signedIn($this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]));
        $languages = $this->app->make(LanguageRepository::class);

        $response = $client->post('/admin/languages', ['code' => 'fr', 'locale' => 'xx_YY', 'name' => 'French', 'native_name' => 'Français', 'direction' => 'ltr', 'url_prefix' => 'en', 'digits' => 'latn', 'calendar' => 'gregorian', 'sort' => '30']);
        self::assertSame(422, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('This locale is not known.', $body);
        self::assertStringContainsString('Another language uses this prefix.', $body);

        $client->post('/admin/languages', ['code' => 'fr', 'locale' => 'fr_FR', 'name' => 'French', 'native_name' => 'Français', 'direction' => 'ltr', 'url_prefix' => 'fr', 'digits' => 'latn', 'calendar' => 'gregorian', 'date_format' => 'dd/MM/yyyy', 'sort' => '30']);
        $languages->forget();
        $french = $languages->find('fr');
        self::assertNotNull($french);
        self::assertFalse($french->isEnabled, 'New languages start disabled');

        $client->post('/admin/languages/fr/enable');
        $client->post('/admin/languages/fr/default');
        $languages->forget();
        self::assertSame('fr', $languages->default()?->code);
        self::assertTrue($languages->find('fr')?->isEnabled);

        $client->post('/admin/languages/fr/disable');
        $languages->forget();
        self::assertTrue($languages->find('fr')?->isEnabled, 'The default language stays enabled');
        self::assertStringContainsString('The default language cannot be disabled.', (string) $client->get('/admin/languages')->getBody());

        $client->post('/admin/languages/ar', ['locale' => 'ar', 'name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'url_prefix' => 'ar', 'digits' => 'arab', 'calendar' => 'islamic-umalqura', 'date_format' => '', 'sort' => '20']);
        $languages->forget();
        self::assertSame('ar@numbers=arab;calendar=islamic-umalqura', $languages->find('ar')?->icuLocale());
        self::assertSame(404, $client->get('/admin/languages/zz')->getStatusCode());
    }

    public function testInvitationsAreSentAndResent(): void
    {
        $client = $this->signedIn($this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]));
        $response = $client->post('/admin/users/invite', ['email' => 'new@example.test', 'display_name' => 'Newcomer', 'admin_locale' => 'ar', 'roles' => [SystemRoles::EDITOR]]);
        self::assertSame(303, $response->getStatusCode());
        $invited = $this->app->make(UserRepository::class)->findByEmail('new@example.test');
        self::assertNotNull($invited);
        self::assertSame(UserStatus::Invited, $invited->status);
        self::assertSame('ar', $invited->adminLocale);
        self::assertCount(1, $this->mailer()->sent);

        $client->post('/admin/users/' . $invited->uuid . '/resend-invitation');
        self::assertCount(2, $this->mailer()->sent);
        self::assertSame(1, $this->db->table('user_tokens')->where('user_id', $invited->id)->whereNull('used_at')->count(), 'Only the newest link works');

        $active = $this->createUser('active@example.test');
        $response = $client->post('/admin/users/' . $active->uuid . '/resend-invitation');
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('already accepted their invitation', (string) $response->getBody());
        self::assertCount(2, $this->mailer()->sent);
    }

    public function testAccountProfileLanguageAndPassword(): void
    {
        $user = $this->createUser('me@example.test', [SystemRoles::VIEWER]);
        $client = $this->signedIn($user);

        $response = $client->post('/account', ['display_name' => '', 'admin_locale' => 'xx', 'timezone' => 'Nowhere/City']);
        self::assertSame(422, $response->getStatusCode());

        $client->post('/account', ['display_name' => 'Mona', 'admin_locale' => 'ar', 'timezone' => 'Asia/Riyadh']);
        $stored = $this->app->make(UserRepository::class)->findById($user->id);
        self::assertSame(['Mona', 'ar', 'Asia/Riyadh'], [$stored?->displayName, $stored?->adminLocale, $stored?->timezone]);
        self::assertStringContainsString('<html lang="ar" dir="rtl"', (string) $client->get('/admin')->getBody(), "The user's language wins");

        $response = $client->post('/account/language', ['locale' => 'en', 'next' => '/account']);
        self::assertSame('/account', $response->getHeaderLine('Location'));
        self::assertStringContainsString('<html lang="en" dir="ltr"', (string) $client->get('/admin')->getBody());
        $response = $client->post('/account/language', ['locale' => 'en', 'next' => 'https://evil.test/']);
        self::assertSame('/admin', $response->getHeaderLine('Location'), 'No open redirect');

        $response = $client->post('/account/password', ['password' => 'short', 'password_confirmation' => 'short']);
        self::assertSame(422, $response->getStatusCode());
        $response = $client->post('/account/password', ['password' => 'violet harbour engine 77', 'password_confirmation' => 'violet harbour engine 77']);
        self::assertSame(303, $response->getStatusCode());
        $client->get('/account');
        self::assertSame(200, $client->get('/account')->getStatusCode(), 'The current session survives the change');

        $other = $this->client();
        $this->signIn($other, $user);
        self::assertStringStartsWith('/login', $other->get('/admin')->getHeaderLine('Location'), 'Sessions bound to the old password end');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'auth.password_changed')->count());
    }

    public function testNotificationsReachTheRightPeopleAndOnlyTheirOwnerCanReadThem(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $viewer = $this->createUser('viewer@example.test', [SystemRoles::VIEWER]);
        $suspended = $this->createUser('gone@example.test', [SystemRoles::ADMINISTRATOR], status: UserStatus::Suspended);

        // Five failed sign-ins lock the account and notify everyone who manages users.
        $login = $this->client();
        $login->get('/login');
        for ($i = 0; $i < AuthenticationService::LOCKOUT_THRESHOLD; ++$i) {
            $login->post('/login', ['email' => 'viewer@example.test', 'password' => 'wrong password ' . $i]);
        }
        $repository = $this->app->make(NotificationRepository::class);
        self::assertSame(1, $repository->unreadCount($admin->id));
        self::assertSame(0, $repository->unreadCount($viewer->id));
        self::assertSame(0, $repository->unreadCount($suspended->id), 'Suspended users are not notified');

        $client = $this->signedIn($admin);
        $html = (string) $client->get('/admin')->getBody();
        self::assertMatchesRegularExpression('#text-bg-danger">1<span class="visually-hidden"> 1 unread notification</span>#', $html);
        $html = (string) $client->get('/account/notifications')->getBody();
        self::assertStringContainsString('The account viewer@example.test was locked for 2 minutes', $html);
        self::assertStringContainsString('href="/admin/users/' . $viewer->uuid . '"', $html);

        $uuid = $this->db->table('notifications')->where('user_id', $admin->id)->value('uuid');
        self::assertIsString($uuid);
        $uuid = $this->uuidText($uuid);
        $intruder = $this->signedIn($viewer);
        $intruder->post('/account/notifications/' . $uuid . '/read');
        self::assertSame(1, $repository->unreadCount($admin->id), "Another user's request changes nothing");

        $client->post('/account/notifications/' . $uuid . '/read');
        self::assertSame(0, $repository->unreadCount($admin->id));

        $notifier = $this->app->make(NotifierInterface::class);
        $notifier->notifyUser($admin->uuid, new Notification('user.roles_changed', Notification::INFO, [], '/account'));
        $notifier->notifyUser($admin->uuid, new Notification('user.two_factor_reset', Notification::WARNING));
        self::assertSame(2, $repository->unreadCount($admin->id));
        $client->post('/account/notifications/read-all');
        self::assertSame(0, $repository->unreadCount($admin->id));
        self::assertStringContainsString('2 notifications marked as read.', (string) $client->get('/account/notifications')->getBody());
    }

    public function testNotificationsRejectUnsafeLinksAndTypes(): void
    {
        foreach ([['user.x', 'https://evil.test/'], ['user.x', '//evil.test'], ['Bad Type', '/admin']] as [$type, $link]) {
            try {
                new Notification($type, Notification::INFO, [], $link);
                self::fail("Accepted $type $link");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function signedIn(User $user): TestClient
    {
        $client = $this->client();
        $this->signIn($client, $user);

        return $client;
    }

    private function uuidText(string $value): string
    {
        if (strlen($value) === 16) {
            $hex = bin2hex($value);

            return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
        }

        return $value;
    }
}
