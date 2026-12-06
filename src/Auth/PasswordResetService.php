<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Auth\RateLimit\RateLimiter;
use Cms\Auth\Token\TokenType;
use Cms\Auth\Token\UserTokens;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\RequestContext;

/**
 * Forgotten passwords (SECURITY.md §4): 256-bit single-use tokens valid for
 * 60 minutes, stored hashed. The response is the same whether or not the
 * account exists.
 */
final readonly class PasswordResetService
{
    public const int IP_MAX = 5;
    public const int EMAIL_MAX = 3;
    public const int WINDOW = 3600;

    public function __construct(
        private UserRepository $users,
        private UserTokens $tokens,
        private RateLimiter $limiter,
        private AuthMailer $mailer,
        private PasswordHasher $hasher,
        private PasswordPolicy $passwords,
        private AuditLoggerInterface $audit,
        private RequestContext $request,
    ) {}

    /**
     * Sends a reset link when the address belongs to an active account.
     * Deliberately returns nothing: the caller shows the same message either way.
     */
    public function request(string $email): void
    {
        $email = UserRepository::normalizeEmail($email);
        $ipKey = 'reset-ip:' . ($this->request->clientIp() ?? 'unknown');
        $emailKey = 'reset-email:' . $email;
        if ($this->limiter->tooManyAttempts($ipKey, self::IP_MAX) || $this->limiter->tooManyAttempts($emailKey, self::EMAIL_MAX)) {
            $this->audit->record('auth.password_reset.throttled');

            return;
        }
        $this->limiter->hit($ipKey, self::WINDOW);
        $this->limiter->hit($emailKey, self::WINDOW);

        $user = $this->users->findByEmail($email);
        if ($user === null || $user->status !== UserStatus::Active) {
            return;
        }
        $token = $this->tokens->issue($user->id, TokenType::PasswordReset);
        $this->mailer->passwordReset($user, $token);
        $this->audit->record('auth.password_reset.requested', 'user', $user->uuid);
    }

    public function isValid(string $token): bool
    {
        return $this->tokens->peek($token, TokenType::PasswordReset) !== null;
    }

    public function reset(string $token, #[\SensitiveParameter] string $password): User
    {
        $userId = $this->tokens->peek($token, TokenType::PasswordReset);
        $user = $userId === null ? null : $this->users->findById($userId);
        if ($user === null || $user->status !== UserStatus::Active) {
            throw ValidationException::single('token', 'password.error.invalid_token');
        }
        $problem = $this->passwords->problem($password, [$user->email, $user->displayName]);
        if ($problem !== null) {
            throw ValidationException::single('password', $problem);
        }
        if ($this->tokens->consume($token, TokenType::PasswordReset) !== $user->id) {
            throw ValidationException::single('token', 'password.error.invalid_token');
        }
        $this->users->setPassword($user->id, $this->hasher->hash($password));
        $this->users->update($user->id, ['failed_logins' => 0, 'locked_until' => null]);
        $this->tokens->revokeAll($user->id, TokenType::PasswordReset);
        $this->audit->record('auth.password_reset.completed', 'user', $user->uuid);

        return $this->users->findById($user->id) ?? $user;
    }
}
