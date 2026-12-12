<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\RateLimit\RateLimiter;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Event\DomainEvent;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Foundation\RequestContext;
use Cms\Security\ActorContext;
use Cms\Session\Session;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Sign-in, the second factor, re-authentication ("sudo") and sign-out
 * (SECURITY.md §4, ADR-023).
 *
 * Throttling:
 *  - per IP: IP_MAX_ATTEMPTS sign-in attempts per IP_WINDOW seconds;
 *  - per account: after LOCKOUT_THRESHOLD consecutive failures the account
 *    locks for 2, 4, 8 … up to 60 minutes, and the owner is emailed once;
 *  - second factor and sudo: SECOND_FACTOR_MAX_ATTEMPTS per user per window,
 *    and failures also count towards the account lockout.
 */
final readonly class AuthenticationService
{
    public const string SESSION_USER = SessionAuthenticator::SESSION_USER;
    public const string SESSION_FINGERPRINT = SessionAuthenticator::SESSION_FINGERPRINT;
    public const string SESSION_AUTHENTICATED_AT = 'auth.at';
    public const string SESSION_SUDO_AT = 'auth.sudo_at';
    public const string SESSION_PENDING_2FA = 'auth.pending_2fa';

    public const int IP_MAX_ATTEMPTS = 20;
    public const int IP_WINDOW = 900;
    public const int LOCKOUT_THRESHOLD = 5;
    public const int MAX_LOCK_MINUTES = 60;
    public const int SECOND_FACTOR_MAX_ATTEMPTS = 5;
    public const int SECOND_FACTOR_WINDOW = 300;
    public const int PENDING_2FA_TTL = 300;
    public const int SUDO_TTL = 900;

    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private TwoFactorService $twoFactor,
        private AuthMailer $mailer,
        private AuditLoggerInterface $audit,
        private ActorContext $actors,
        private RequestContext $request,
        private ClockInterface $clock,
        private NotifierInterface $notifier,
        private EventDispatcherInterface $events,
    ) {}

    public function attempt(Session $session, string $email, #[\SensitiveParameter] string $password): LoginResult
    {
        $ipKey = 'login-ip:' . ($this->request->clientIp() ?? 'unknown');
        $loggedEmail = filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower(trim($email)) : null;
        if ($this->limiter->tooManyAttempts($ipKey, self::IP_MAX_ATTEMPTS)) {
            $this->audit->record('auth.login.throttled', null, null, ['email' => $loggedEmail]);

            return LoginResult::Throttled;
        }
        $this->limiter->hit($ipKey, self::IP_WINDOW);

        $user = $this->users->findByEmail($email);
        if ($user === null) {
            $this->hasher->verifyDummy($password);
            $this->audit->record('auth.login.failed', null, null, ['email' => $loggedEmail, 'reason' => 'unknown_account']);

            return LoginResult::Failed;
        }
        if ($user->isLocked($this->clock->now())) {
            $this->hasher->verifyDummy($password);
            $this->audit->record('auth.login.failed', 'user', $user->uuid, ['reason' => 'locked']);

            return LoginResult::Throttled;
        }
        if ($user->passwordHash === null || !$this->hasher->verify($password, $user->passwordHash)) {
            $this->registerFailure($user, 'bad_password');

            return LoginResult::Failed;
        }
        if ($user->status !== UserStatus::Active) {
            $this->audit->record('auth.login.failed', 'user', $user->uuid, ['reason' => 'status_' . $user->status->value]);

            return LoginResult::Failed;
        }
        if ($this->hasher->needsRehash($user->passwordHash)) {
            $this->users->update($user->id, ['password_hash' => $this->hasher->hash($password)]);
            $user = $this->users->findById($user->id) ?? $user;
        }

        if ($user->hasTwoFactor()) {
            $session->regenerate();
            $session->remove(self::SESSION_USER);
            $session->set(self::SESSION_PENDING_2FA, ['user' => $user->uuid, 'at' => $this->clock->now()->getTimestamp()]);
            $this->audit->record('auth.login.password_verified', 'user', $user->uuid);

            return LoginResult::TwoFactorRequired;
        }

        $this->complete($session, $user, 'password');

        return LoginResult::Success;
    }

    /**
     * The user waiting for their second factor, if the pending sign-in is still fresh.
     */
    public function pendingTwoFactorUser(Session $session): ?User
    {
        $pending = $session->get(self::SESSION_PENDING_2FA);
        if (!is_array($pending) || !is_string($pending['user'] ?? null) || !is_int($pending['at'] ?? null)
            || $this->clock->now()->getTimestamp() - $pending['at'] > self::PENDING_2FA_TTL) {
            $session->remove(self::SESSION_PENDING_2FA);

            return null;
        }
        $user = $this->users->findByUuid($pending['user']);
        if ($user === null || $user->status !== UserStatus::Active || !$user->hasTwoFactor()) {
            $session->remove(self::SESSION_PENDING_2FA);

            return null;
        }

        return $user;
    }

    public function attemptSecondFactor(Session $session, #[\SensitiveParameter] string $code): LoginResult
    {
        $user = $this->pendingTwoFactorUser($session);
        if ($user === null) {
            return LoginResult::Failed;
        }
        $key = '2fa:' . $user->uuid;
        if ($user->isLocked($this->clock->now()) || $this->limiter->tooManyAttempts($key, self::SECOND_FACTOR_MAX_ATTEMPTS)) {
            $session->remove(self::SESSION_PENDING_2FA);
            $this->audit->record('auth.two_factor.throttled', 'user', $user->uuid);

            return LoginResult::Throttled;
        }
        $this->limiter->hit($key, self::SECOND_FACTOR_WINDOW);

        $method = $this->twoFactor->verify($user, $code);
        if ($method === null) {
            $this->registerFailure($user, 'bad_second_factor');

            return LoginResult::Failed;
        }
        $this->limiter->clear($key);
        $this->complete($session, $user, $method);

        return LoginResult::Success;
    }

    /**
     * Re-authentication for dangerous actions ("sudo mode", SUDO_TTL seconds).
     */
    public function confirmPassword(Session $session, User $user, #[\SensitiveParameter] string $password): LoginResult
    {
        $key = 'sudo:' . $user->uuid;
        if ($this->limiter->tooManyAttempts($key, self::SECOND_FACTOR_MAX_ATTEMPTS)) {
            return LoginResult::Throttled;
        }
        $this->limiter->hit($key, self::IP_WINDOW);
        if ($user->passwordHash === null || !$this->hasher->verify($password, $user->passwordHash)) {
            $this->registerFailure($user, 'bad_password_sudo');

            return LoginResult::Failed;
        }
        $this->limiter->clear($key);
        $session->set(self::SESSION_SUDO_AT, $this->clock->now()->getTimestamp());
        $this->audit->record('auth.sudo.confirmed', 'user', $user->uuid);

        return LoginResult::Success;
    }

    public function inSudoMode(Session $session): bool
    {
        $at = $session->get(self::SESSION_SUDO_AT);

        return is_int($at) && $this->clock->now()->getTimestamp() - $at <= self::SUDO_TTL;
    }

    public function logout(Session $session): void
    {
        $uuid = $session->get(self::SESSION_USER);
        if (is_string($uuid)) {
            $this->audit->record('auth.logout', 'user', $uuid);
        }
        $session->invalidate();
        $this->actors->set(Actor::anonymous());
    }

    /**
     * Refreshes the session fingerprint after the signed-in user changed their
     * own password, so this session stays signed in and all others end.
     */
    public function refresh(Session $session, User $user): void
    {
        $session->regenerate();
        $session->set(self::SESSION_FINGERPRINT, $user->sessionFingerprint());
    }

    private function complete(Session $session, User $user, string $method): void
    {
        $now = $this->clock->now();
        $session->regenerate();
        $session->remove(self::SESSION_PENDING_2FA);
        $session->set(self::SESSION_USER, $user->uuid);
        $session->set(self::SESSION_FINGERPRINT, $user->sessionFingerprint());
        $session->set(self::SESSION_AUTHENTICATED_AT, $now->getTimestamp());
        $session->set(self::SESSION_SUDO_AT, $now->getTimestamp());
        $this->users->update($user->id, [
            'failed_logins' => 0,
            'locked_until' => null,
            'last_login_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        ]);
        $this->actors->set(Actor::user($user->uuid, $user->email));
        $this->audit->record('auth.login.succeeded', 'user', $user->uuid, ['method' => $method]);
        $this->events->dispatch(new DomainEvent('user.login', ['uuid' => $user->uuid]));
    }

    private function registerFailure(User $user, string $reason): void
    {
        $failures = $user->failedLogins + 1;
        $values = ['failed_logins' => min($failures, 65535)];
        $lockMinutes = null;
        if ($failures >= self::LOCKOUT_THRESHOLD) {
            $lockMinutes = min(self::MAX_LOCK_MINUTES, 2 ** ($failures - self::LOCKOUT_THRESHOLD + 1));
            $values['locked_until'] = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))
                ->modify(sprintf('+%d minutes', $lockMinutes))->format('Y-m-d H:i:s.u');
        }
        $this->users->update($user->id, $values);
        $this->audit->record('auth.login.failed', 'user', $user->uuid, ['reason' => $reason, 'failures' => $failures, 'locked_minutes' => $lockMinutes]);
        if ($failures === self::LOCKOUT_THRESHOLD) {
            $this->audit->record('auth.account.locked', 'user', $user->uuid, ['minutes' => $lockMinutes]);
            $this->mailer->accountLocked($user, $lockMinutes ?? 0);
            $this->notifier->notifyPermission(CorePermissions::USERS_MANAGE, new Notification(
                'auth.account_locked',
                Notification::WARNING,
                ['email' => $user->email, 'minutes' => $lockMinutes ?? 0],
                '/admin/users/' . $user->uuid,
            ));
        }
    }
}
