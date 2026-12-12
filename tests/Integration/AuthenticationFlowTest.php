<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Audit\AuditVerifier;
use Cms\Auth\AuthenticationService;
use Cms\Auth\InvitationService;
use Cms\Auth\PasswordResetService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\Totp\Base32;
use Cms\Auth\Totp\Totp;
use Cms\Auth\TwoFactorService;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Auth\Actor;
use Cms\Database\Row;
use Cms\Http\Routing\Router;
use Cms\Security\ActorContext;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * Phase 4 security suite: sign-in, lockout, throttling, two-factor, sudo,
 * password reset, invitations, session handling and CSRF, through the full
 * HTTP pipeline against a real database.
 */
#[CoversClass(AuthenticationService::class)]
#[CoversClass(TwoFactorService::class)]
#[CoversClass(PasswordResetService::class)]
#[CoversClass(InvitationService::class)]
final class AuthenticationFlowTest extends AuthTestCase
{
    public function testSignInRenewsTheSessionAndSignOutEndsIt(): void
    {
        $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $client->get('/login');
        $before = $client->cookies()['cms_session'] ?? null;
        self::assertNotNull($before, 'The sign-in form starts a session for its CSRF token');

        $response = $this->login($client, 'editor@example.test');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin', $response->getHeaderLine('Location'));
        self::assertNotSame($before, $client->cookies()['cms_session'] ?? null, 'Session fixation: the ID changes at sign-in');
        self::assertMatchesRegularExpression('/; HttpOnly; SameSite=Lax$/', $response->getHeaderLine('Set-Cookie'));
        self::assertSame(200, $client->get('/admin')->getStatusCode());

        $logout = $client->post('/logout');
        self::assertSame('/login?notice=logged_out', $logout->getHeaderLine('Location'));
        self::assertSame(303, $client->get('/admin')->getStatusCode(), 'Signed out');

        $old = $this->client();
        $old->send($old->request('GET', '/admin')->withCookieParams(['cms_session' => (string) $before]));
        self::assertSame(303, $old->get('/admin')->getStatusCode(), 'The pre-sign-in session ID grants nothing');
    }

    public function testFailuresAreGenericAndLockTheAccountProgressively(): void
    {
        $user = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $client->get('/login');

        $unknown = $this->login($client, 'nobody@example.test');
        $wrong = $this->login($client, 'editor@example.test', 'not the password at all');
        self::assertSame(422, $unknown->getStatusCode());
        self::assertSame(self::withoutToken($unknown), str_replace('editor@example.test', 'nobody@example.test', self::withoutToken($wrong)), 'Unknown accounts and wrong passwords look the same');

        for ($i = 2; $i <= 5; ++$i) {
            self::assertSame(422, $this->login($client, 'editor@example.test', 'wrong password ' . $i)->getStatusCode());
        }
        self::assertCount(1, $this->mailer()->sent, 'The owner is told once, when the account locks');
        self::assertStringContainsString('locked for 2 minutes', $this->mailer()->sent[0]->text);
        self::assertSame(429, $this->login($client, 'editor@example.test')->getStatusCode(), 'Locked: even the right password is refused');

        $this->clock()->advance('+3 minutes');
        self::assertSame(422, $this->login($client, 'editor@example.test', 'wrong again')->getStatusCode());
        $locked = $this->app->make(UserRepository::class)->findById($user->id);
        self::assertNotNull($locked?->lockedUntil);
        self::assertSame('2026-12-07 09:07', $locked->lockedUntil->format('Y-m-d H:i'), 'The second lock is longer (4 minutes)');

        $this->clock()->advance('+5 minutes');
        self::assertSame(303, $this->login($client, 'editor@example.test')->getStatusCode());
        self::assertSame(0, $this->app->make(UserRepository::class)->findById($user->id)?->failedLogins, 'Success resets the counter');
    }

    public function testSignInAttemptsAreLimitedPerAddress(): void
    {
        $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $client->get('/login');
        for ($i = 1; $i <= AuthenticationService::IP_MAX_ATTEMPTS; ++$i) {
            self::assertSame(422, $this->login($client, "guess{$i}@example.test")->getStatusCode());
        }
        self::assertSame(429, $this->login($client, 'editor@example.test')->getStatusCode());

        $elsewhere = new TestClient($this->app, ['REMOTE_ADDR' => '198.51.100.20']);
        $elsewhere->get('/login');
        self::assertSame(303, $this->login($elsewhere, 'editor@example.test')->getStatusCode(), 'Another address is not affected');

        $this->clock()->advance('+16 minutes');
        self::assertSame(303, $this->login($client, 'editor@example.test')->getStatusCode(), 'The window resets');
    }

    public function testTheSecondFactorIsRequiredAndCannotBeBypassedOrReplayed(): void
    {
        $this->createUser('admin@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $client->get('/login');
        $response = $this->login($client, 'admin@example.test');
        self::assertSame('/login/2fa', $response->getHeaderLine('Location'));
        self::assertSame(303, $client->get('/admin')->getStatusCode(), 'Password alone does not sign in');

        $client->get('/login/2fa');
        self::assertSame(422, $client->post('/login/2fa', ['code' => '000000'])->getStatusCode());
        $code = $this->currentCode();
        self::assertSame('/admin', $client->post('/login/2fa', ['code' => $code])->getHeaderLine('Location'));
        self::assertSame(200, $client->get('/admin')->getStatusCode());

        $again = $this->client();
        $again->get('/login');
        $this->login($again, 'admin@example.test');
        $again->get('/login/2fa');
        self::assertSame(422, $again->post('/login/2fa', ['code' => $code])->getStatusCode(), 'A used code cannot be replayed');

        $this->clock()->advance('+6 minutes');
        self::assertSame(303, $again->post('/login/2fa', ['code' => $this->currentCode()])->getStatusCode());
        self::assertSame(303, $again->get('/admin')->getStatusCode(), 'The pending sign-in expired after 5 minutes');
    }

    public function testSecondFactorGuessesAreLimited(): void
    {
        $this->createUser('admin@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $client->get('/login');
        $this->login($client, 'admin@example.test');
        $client->get('/login/2fa');
        for ($i = 0; $i < AuthenticationService::SECOND_FACTOR_MAX_ATTEMPTS; ++$i) {
            self::assertSame(422, $client->post('/login/2fa', ['code' => sprintf('%06d', $i)])->getStatusCode());
        }
        self::assertSame(429, $client->post('/login/2fa', ['code' => $this->currentCode()])->getStatusCode());
        self::assertSame(303, $client->get('/admin')->getStatusCode());
    }

    public function testRolesThatRequireTwoFactorForceEnrolmentAndRecoveryCodesWorkOnce(): void
    {
        $user = $this->createUser('admin@example.test', [SystemRoles::SUPER_ADMIN]);
        $client = $this->client();
        $client->get('/login');
        $this->login($client, 'admin@example.test');
        self::assertSame('/account/2fa', $client->get('/admin')->getHeaderLine('Location'), 'Enrolment comes first');

        $page = (string) $client->get('/account/2fa')->getBody();
        self::assertSame(1, preg_match('/id="secret">([A-Z2-7 ]+)</', $page, $m));
        $secret = Base32::decode($m[1] ?? '');
        self::assertStringContainsString('otpauth://totp/', $page);
        $codes = (string) $client->post('/account/2fa/enable', ['code' => Totp::code($secret, Totp::step($this->clock()->now()->getTimestamp()))])->getBody();
        self::assertSame(10, preg_match_all('/<li>([a-z0-9]{5}-[a-z0-9]{5})<\/li>/', $codes, $found));
        self::assertSame(200, $client->get('/admin')->getStatusCode());
        self::assertSame(422, $client->post('/account/2fa/disable')->getStatusCode(), 'The role requires 2FA');

        $recovery = $found[1][0];
        foreach ([303, 422] as $expected) {
            $next = $this->client();
            $next->get('/login');
            $this->login($next, 'admin@example.test');
            $next->get('/login/2fa');
            self::assertSame($expected, $next->post('/login/2fa', ['code' => $recovery])->getStatusCode());
        }
        $fresh = $this->app->make(UserRepository::class)->findById($user->id);
        self::assertNotNull($fresh);
        self::assertSame(9, $this->app->make(TwoFactorService::class)->remainingRecoveryCodes($fresh));
    }

    public function testSensitivePagesNeedARecentPassword(): void
    {
        $user = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $this->signIn($client, $user);
        self::assertSame(200, $client->get('/account/2fa')->getStatusCode());

        $this->clock()->advance('+16 minutes');
        self::assertSame('/sudo?next=%2Faccount%2F2fa', $client->get('/account/2fa')->getHeaderLine('Location'));
        self::assertSame(303, $client->post('/account/2fa/enable', ['code' => '123456'])->getStatusCode(), 'Posts are refused too');
        $client->get('/sudo?next=%2Faccount%2F2fa');
        self::assertSame(422, $client->post('/sudo', ['password' => 'wrong password here', 'next' => '/account/2fa'])->getStatusCode());
        self::assertSame('/account/2fa', $client->post('/sudo', ['password' => self::PASSWORD, 'next' => '/account/2fa'])->getHeaderLine('Location'));
        self::assertSame(200, $client->get('/account/2fa')->getStatusCode());
    }

    public function testPasswordResetIsSingleUseExpiresAndEndsOtherSessions(): void
    {
        $user = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $elsewhere = $this->client();
        $this->signIn($elsewhere, $user);
        self::assertSame(200, $elsewhere->get('/admin')->getStatusCode());

        $client = $this->client();
        $client->get('/password/forgot');
        $unknown = $client->post('/password/forgot', ['email' => 'nobody@example.test']);
        self::assertSame([], $this->mailer()->sent, 'Nothing is sent for unknown addresses');
        $client->get('/password/forgot');
        $known = $client->post('/password/forgot', ['email' => 'editor@example.test']);
        self::assertSame(self::withoutToken($unknown), self::withoutToken($known), 'The answer does not reveal whether the account exists');
        $token = $this->mailer()->lastToken();
        self::assertNotNull($token);
        $mail = $this->mailer()->last();
        self::assertNotNull($mail);
        self::assertStringContainsString('http://localhost/password/reset/' . $token, $mail->text);

        $client->get('/password/reset/' . $token);
        self::assertSame(422, $client->post('/password/reset/' . $token, ['password' => 'password1234', 'password_confirmation' => 'password1234'])->getStatusCode());
        self::assertSame('/login?notice=password_reset', $client->post('/password/reset/' . $token, ['password' => 'amber canyon whistle 77', 'password_confirmation' => 'amber canyon whistle 77'])->getHeaderLine('Location'));
        self::assertSame(410, $client->get('/password/reset/' . $token)->getStatusCode(), 'Single use');
        self::assertSame(303, $elsewhere->get('/admin')->getStatusCode(), 'Other sessions end when the password changes');
        $client->get('/login');
        self::assertSame(303, $this->login($client, 'editor@example.test', 'amber canyon whistle 77')->getStatusCode());

        $client->get('/password/forgot');
        $client->post('/password/forgot', ['email' => 'editor@example.test']);
        $expired = (string) $this->mailer()->lastToken();
        $this->clock()->advance('+61 minutes');
        self::assertSame(410, $client->get('/password/reset/' . $expired)->getStatusCode(), 'Valid for 60 minutes');
    }

    public function testInvitationsCreateAnAccountOnceAndExpire(): void
    {
        $actors = $this->app->make(ActorContext::class);
        $invite = $actors->runAs(Actor::system('test'), fn(): array => $this->app->make(InvitationService::class)->invite('author@example.test', 'Author', [SystemRoles::AUTHOR], 'ar'));
        self::assertIsArray($invite);
        self::assertTrue($invite['sent']);
        $mail = $this->mailer()->last();
        self::assertNotNull($mail);
        self::assertStringContainsString('دعاك', $mail->text, 'Sent in the invitee\'s language');
        $token = (string) $this->mailer()->lastToken();

        $client = $this->client();
        self::assertSame(200, $client->get('/invite/' . $token)->getStatusCode());
        self::assertSame(422, $client->post('/invite/' . $token, ['password' => 'author@example.test x', 'password_confirmation' => 'author@example.test x'])->getStatusCode(), 'No personal data in passwords');
        self::assertSame(303, $client->post('/invite/' . $token, ['password' => 'violet harbour signal 9', 'password_confirmation' => 'violet harbour signal 9'])->getStatusCode());
        self::assertSame(410, $client->get('/invite/' . $token)->getStatusCode());
        $client->get('/login');
        self::assertSame(303, $this->login($client, 'author@example.test', 'violet harbour signal 9')->getStatusCode());

        $later = $actors->runAs(Actor::system('test'), fn(): array => $this->app->make(InvitationService::class)->invite('late@example.test', 'Late', [], 'en'));
        self::assertIsArray($later);
        $this->clock()->advance('+8 days');
        self::assertSame(410, $client->get('/invite/' . $this->mailer()->lastToken())->getStatusCode(), 'Valid for 7 days');
    }

    public function testSuspendedUsersAreSignedOutAndCannotSignIn(): void
    {
        $user = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $this->signIn($client, $user);
        self::assertSame(200, $client->get('/admin')->getStatusCode());
        $this->app->make(UserRepository::class)->update($user->id, ['status' => UserStatus::Suspended->value]);
        self::assertSame(303, $client->get('/admin')->getStatusCode());
        $client->get('/login');
        self::assertSame(422, $this->login($client, 'editor@example.test')->getStatusCode());
    }

    public function testRedirectsAfterSignInStayOnTheSite(): void
    {
        $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        foreach (['//evil.example/x' => '/admin', 'https://evil.example/' => '/admin', '/\\evil.example' => '/admin', '/account/2fa' => '/account/2fa'] as $next => $expected) {
            $client = $this->client();
            $client->get('/login');
            self::assertSame($expected, $this->login($client, 'editor@example.test', self::PASSWORD, $next)->getHeaderLine('Location'), $next);
        }
    }

    public function testEveryUnsafeRouteRequiresTheCsrfToken(): void
    {
        $user = $this->createUser('admin@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->signIn($client, $user);
        $count = 0;
        foreach ($this->app->make(Router::class)->routes() as $route) {
            if ($route->path === '/install') {
                continue; // Closed (404) on an installed site, before CSRF; covered by InstallerHttpTest.
            }
            if (str_starts_with($route->path, '/api/')) {
                continue; // The API takes no cookies, so no CSRF applies; ContentApiReadTest checks that sessions are ignored there.
            }
            foreach (array_diff($route->methods, ['GET']) as $method) {
                $path = (string) preg_replace('/\{[a-z_]+:[^}]+\}\}?/', str_repeat('a', 64), $route->path);
                self::assertSame(419, $client->send($client->request($method, $path)->withParsedBody([]))->getStatusCode(), $method . ' ' . $route->path);
                self::assertSame(419, $client->send($client->request($method, $path)->withParsedBody(['_csrf' => str_repeat('0', 64)]))->getStatusCode(), $method . ' ' . $route->path);
                ++$count;
            }
        }
        self::assertGreaterThan(5, $count);
        self::assertSame(200, $client->get('/admin')->getStatusCode(), 'Still signed in: rejected requests changed nothing');
    }

    public function testTheAuditChainRecordsTheFlowsAndVerifies(): void
    {
        $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $client = $this->client();
        $client->get('/login');
        $this->login($client, 'editor@example.test', 'wrong password here');
        $this->login($client, 'editor@example.test');
        $client->get('/admin');
        $client->post('/logout');

        $actions = array_map(static fn(array $r): string => Row::string($r, 'action'), $this->db->table('audit_log')->select('action')->orderBy('id')->get());
        self::assertSame(['auth.login.failed', 'auth.login.succeeded', 'auth.logout'], $actions);
        $failed = $this->db->table('audit_log')->where('action', 'auth.login.failed')->first();
        self::assertSame('anonymous', $failed['actor_type'] ?? null);
        $result = $this->app->make(AuditVerifier::class)->verify();
        self::assertTrue($result['valid']);
        self::assertSame(3, $result['entries']);
    }

    private function login(TestClient $client, string $email, string $password = self::PASSWORD, ?string $next = null): ResponseInterface
    {
        $body = ['email' => $email, 'password' => $password];
        if ($next !== null) {
            $body['next'] = $next;
        }
        return $client->post('/login', $body);
    }

    private static function withoutToken(ResponseInterface $response): string
    {
        return (string) preg_replace('/value="[a-f0-9]{64}"/', '', (string) $response->getBody());
    }
}
