<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Totp\RecoveryCodes;
use Cms\Auth\Totp\Totp;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\Encrypter;
use Psr\Clock\ClockInterface;

/**
 * TOTP two-factor authentication and recovery codes (ADR-023). Secrets and
 * recovery-code hashes are encrypted with the app key.
 *
 * Enabling and disabling are self-service: the current actor must be the
 * user concerned (administrators reset another user's 2FA through UserService).
 */
final readonly class TwoFactorService
{
    public function __construct(
        private UserRepository $users,
        private Encrypter $encrypter,
        private ClockInterface $clock,
        private ActorContext $actors,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * Checks a TOTP code or a recovery code during sign-in and consumes it.
     *
     * @return 'totp'|'recovery'|null
     */
    public function verify(User $user, #[\SensitiveParameter] string $code): ?string
    {
        if (!$user->hasTwoFactor() || $user->twoFactorSecretEnc === null) {
            return null;
        }
        $step = Totp::verify($this->encrypter->decrypt($user->twoFactorSecretEnc), $code, $this->clock->now()->getTimestamp(), $user->twoFactorLastStep);
        if ($step !== null) {
            $this->users->update($user->id, ['two_factor_last_step' => $step]);

            return 'totp';
        }
        if (preg_match('/^[a-z0-9]{5}-?[a-z0-9]{5}$/iD', trim($code)) === 1) {
            $remaining = RecoveryCodes::consume($this->recoveryHashes($user), trim($code));
            if ($remaining !== null) {
                $this->storeRecoveryHashes($user->id, $remaining);
                $this->audit->record('auth.two_factor.recovery_code_used', 'user', $user->uuid, ['remaining' => count($remaining)]);

                return 'recovery';
            }
        }

        return null;
    }

    public function newSecret(): string
    {
        return Totp::generateSecret();
    }

    /**
     * Turns 2FA on after the user proved their app produces valid codes.
     *
     * @return list<string> recovery codes, shown once
     */
    public function enable(User $user, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): array
    {
        $this->assertSelf($user);
        if ($user->hasTwoFactor()) {
            throw ValidationException::single('code', 'two_factor.error.already_enabled');
        }
        $step = Totp::verify($secret, $code, $this->clock->now()->getTimestamp(), null);
        if ($step === null) {
            throw ValidationException::single('code', 'two_factor.error.invalid_code');
        }
        $codes = RecoveryCodes::generate();
        $this->users->update($user->id, [
            'two_factor_secret_enc' => $this->encrypter->encrypt($secret),
            'two_factor_recovery_enc' => $this->encryptHashes(array_map(RecoveryCodes::hash(...), $codes)),
            'two_factor_enabled_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'two_factor_last_step' => $step,
        ]);
        $this->audit->record('auth.two_factor.enabled', 'user', $user->uuid);

        return $codes;
    }

    public function disable(User $user): void
    {
        $this->assertSelf($user);
        if ($this->users->requiresTwoFactor($user->id)) {
            throw ValidationException::single('two_factor', 'two_factor.error.required_by_role');
        }
        $this->users->update($user->id, ['two_factor_secret_enc' => null, 'two_factor_recovery_enc' => null, 'two_factor_enabled_at' => null, 'two_factor_last_step' => null]);
        $this->audit->record('auth.two_factor.disabled', 'user', $user->uuid);
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $this->assertSelf($user);
        if (!$user->hasTwoFactor()) {
            throw ValidationException::single('two_factor', 'two_factor.error.not_enabled');
        }
        $codes = RecoveryCodes::generate();
        $this->storeRecoveryHashes($user->id, array_map(RecoveryCodes::hash(...), $codes));
        $this->audit->record('auth.two_factor.recovery_codes_regenerated', 'user', $user->uuid);

        return $codes;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($this->recoveryHashes($user));
    }

    /**
     * @return list<string>
     */
    private function recoveryHashes(User $user): array
    {
        if ($user->twoFactorRecoveryEnc === null) {
            return [];
        }
        $decoded = json_decode($this->encrypter->decrypt($user->twoFactorRecoveryEnc), true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
    }

    /**
     * @param list<string> $hashes
     */
    private function storeRecoveryHashes(int $userId, array $hashes): void
    {
        $this->users->update($userId, ['two_factor_recovery_enc' => $this->encryptHashes($hashes)]);
    }

    /**
     * @param list<string> $hashes
     */
    private function encryptHashes(array $hashes): string
    {
        return $this->encrypter->encrypt(json_encode($hashes, JSON_THROW_ON_ERROR));
    }

    private function assertSelf(User $user): void
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::User || $actor->id !== $user->uuid) {
            throw new AuthorizationException('account.two_factor');
        }
    }
}
