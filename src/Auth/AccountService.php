<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Security\ActorContext;
use Cms\Session\Session;

/**
 * Self-service changes to the signed-in user's own account: profile,
 * administration language, timezone and password. The current actor must
 * be that user.
 */
final readonly class AccountService
{
    public function __construct(
        private UserRepository $users,
        private ActorContext $actors,
        private PasswordHasher $hasher,
        private PasswordPolicy $passwords,
        private AuthenticationService $auth,
        private TranslatorInterface $translator,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function updateProfile(User $user, string $displayName, string $locale, string $timezone): User
    {
        $this->assertSelf($user);
        $displayName = trim($displayName);
        $errors = [];
        if ($displayName === '') {
            $errors['display_name'] = 'validation.required';
        } elseif (mb_strlen($displayName) > 191 || preg_match('/[\p{Cc}\p{Cf}]/u', $displayName) === 1) {
            $errors['display_name'] = 'validation.too_long';
        }
        if (!in_array($locale, $this->translator->available(), true)) {
            $errors['admin_locale'] = 'validation.invalid';
        }
        if ($timezone !== '' && !in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'validation.timezone';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $values = ['display_name' => $displayName, 'admin_locale' => $locale, 'timezone' => $timezone === '' ? null : $timezone];
        $changes = array_filter($values, static fn(mixed $value, string $key): bool => $value !== match ($key) {
            'display_name' => $user->displayName,
            'admin_locale' => $user->adminLocale,
            default => $user->timezone,
        }, ARRAY_FILTER_USE_BOTH);
        if ($changes !== []) {
            $this->users->update($user->id, $changes);
            $this->audit->record('user.profile_updated', 'user', $user->uuid, ['changed' => array_keys($changes)]);
        }

        return $this->users->findById($user->id) ?? $user;
    }

    /**
     * Changes only the administration language (the language switcher).
     *
     * @throws ValidationException
     */
    public function switchLanguage(User $user, string $locale): void
    {
        $this->assertSelf($user);
        if (!in_array($locale, $this->translator->available(), true)) {
            throw ValidationException::single('locale', 'validation.invalid');
        }
        if ($locale !== $user->adminLocale) {
            $this->users->update($user->id, ['admin_locale' => $locale]);
        }
    }

    /**
     * Sets a new password and signs out every other session. Call only in
     * sudo mode (the controller checks it).
     *
     * @throws ValidationException
     */
    public function changePassword(Session $session, User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation): void
    {
        $this->assertSelf($user);
        if ($password !== $confirmation) {
            throw ValidationException::single('password_confirmation', 'password.error.mismatch');
        }
        $problem = $this->passwords->problem($password, [$user->email, $user->displayName]);
        if ($problem !== null) {
            throw ValidationException::single('password', $problem);
        }
        $this->users->setPassword($user->id, $this->hasher->hash($password));
        $updated = $this->users->findById($user->id) ?? throw new \LogicException('The user disappeared.');
        $this->auth->refresh($session, $updated);
        $this->audit->record('auth.password_changed', 'user', $user->uuid);
    }

    private function assertSelf(User $user): void
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::User || $actor->id !== $user->uuid) {
            throw new AuthorizationException('account.self');
        }
    }
}
