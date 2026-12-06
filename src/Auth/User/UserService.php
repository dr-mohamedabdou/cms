<?php

declare(strict_types=1);

namespace Cms\Auth\User;

use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\Rbac\UserPolicy;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Contracts\Validation\ValidationException;

/**
 * Managing user accounts. Every method authorizes and audits (CLAUDE.md rule 6).
 */
final readonly class UserService
{
    public const array LOCALES = ['en', 'ar'];

    public function __construct(
        private UserRepository $users,
        private AuthorizerInterface $authorizer,
        private RbacAuthorizer $rbac,
        private UserPolicy $policy,
        private PasswordHasher $hasher,
        private PasswordPolicy $passwords,
        private AuditLoggerInterface $audit,
        private NotifierInterface $notifier,
    ) {}

    /**
     * @param list<string> $roles
     */
    public function create(string $email, string $displayName, #[\SensitiveParameter] ?string $password, array $roles, string $locale = 'en'): User
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        if ($roles !== []) {
            $this->authorizer->authorize(CorePermissions::USERS_MANAGE_ROLES);
        }
        $this->policy->assertCanGrantOnCreate($roles);

        $email = UserRepository::normalizeEmail($email);
        $displayName = trim($displayName);
        $errors = [];
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 191) {
            $errors['email'] = 'validation.email';
        } elseif ($this->users->emailExists($email)) {
            $errors['email'] = 'users.error.email_taken';
        }
        if ($displayName === '' || mb_strlen($displayName) > 191 || preg_match('/[\x00-\x1F\x7F]/', $displayName) === 1) {
            $errors['display_name'] = 'validation.required';
        }
        if ($password !== null && ($problem = $this->passwords->problem($password, [$email, $displayName])) !== null) {
            $errors['password'] = $problem;
        }
        if (!in_array($locale, self::LOCALES, true)) {
            $errors['locale'] = 'validation.invalid';
        }
        $unknown = array_diff($roles, $this->users->existingRoleSlugs());
        if ($unknown !== []) {
            $errors['roles'] = 'users.error.unknown_role';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $user = $this->users->create(
            $email,
            $displayName,
            $password !== null ? $this->hasher->hash($password) : null,
            $password !== null ? UserStatus::Active : UserStatus::Invited,
            $locale,
        );
        if ($roles !== []) {
            $this->users->setRoles($user->id, array_values(array_unique($roles)));
        }
        $this->rbac->forget();
        $this->audit->record('user.created', 'user', $user->uuid, ['email' => $email, 'roles' => $roles, 'status' => $user->status->value]);

        return $user;
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(string $uuid, array $roles): void
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE_ROLES);
        $user = $this->find($uuid);
        $roles = array_values(array_unique($roles));
        if (array_diff($roles, $this->users->existingRoleSlugs()) !== []) {
            throw ValidationException::single('roles', 'users.error.unknown_role');
        }
        $this->policy->assertCanChangeRoles($user, $roles);
        $before = $this->users->roleSlugs($user->id);
        $this->users->setRoles($user->id, $roles);
        $this->rbac->forget();
        $this->audit->record('user.roles_changed', 'user', $user->uuid, ['from' => $before, 'to' => $roles]);
        $after = $roles;
        sort($after);
        if ($before !== $after) {
            $this->notifier->notifyUser($user->uuid, new Notification('user.roles_changed', Notification::INFO, [], '/account'));
        }
    }

    /**
     * Changes another user's name and administration language.
     *
     * @throws ValidationException
     */
    public function updateProfile(string $uuid, string $displayName, string $locale): User
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->find($uuid);
        $this->policy->assertCanChangeStatus($user, false);
        $displayName = trim($displayName);
        $errors = [];
        if ($displayName === '' || mb_strlen($displayName) > 191 || preg_match('/[\x00-\x1F\x7F]/', $displayName) === 1) {
            $errors['display_name'] = 'validation.required';
        }
        if (!in_array($locale, self::LOCALES, true)) {
            $errors['admin_locale'] = 'validation.invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($displayName !== $user->displayName || $locale !== $user->adminLocale) {
            $this->users->update($user->id, ['display_name' => $displayName, 'admin_locale' => $locale]);
            $this->audit->record('user.updated', 'user', $user->uuid, ['display_name' => $displayName, 'admin_locale' => $locale]);
        }

        return $this->find($uuid);
    }

    public function suspend(string $uuid): void
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->find($uuid);
        $this->policy->assertCanChangeStatus($user, true);
        $this->users->update($user->id, ['status' => UserStatus::Suspended->value]);
        $this->rbac->forget();
        $this->audit->record('user.suspended', 'user', $user->uuid);
    }

    public function activate(string $uuid): void
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->find($uuid);
        if ($user->passwordHash === null) {
            throw ValidationException::single('user', 'users.error.invite_pending');
        }
        $this->policy->assertCanChangeStatus($user, false);
        $this->users->update($user->id, ['status' => UserStatus::Active->value]);
        $this->rbac->forget();
        $this->audit->record('user.activated', 'user', $user->uuid);
    }

    public function unlock(string $uuid): void
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->find($uuid);
        $this->users->update($user->id, ['failed_logins' => 0, 'locked_until' => null]);
        $this->audit->record('user.unlocked', 'user', $user->uuid);
    }

    /**
     * Turns off two-factor authentication for another user (lost device).
     */
    public function resetTwoFactor(string $uuid): void
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->find($uuid);
        $this->policy->assertCanChangeStatus($user, false);
        $this->users->update($user->id, ['two_factor_secret_enc' => null, 'two_factor_recovery_enc' => null, 'two_factor_enabled_at' => null, 'two_factor_last_step' => null]);
        $this->audit->record('user.two_factor_reset', 'user', $user->uuid);
        $this->notifier->notifyUser($user->uuid, new Notification('user.two_factor_reset', Notification::WARNING, [], '/account/2fa'));
    }

    /**
     * @return list<array{user: User, roles: list<string>}>
     */
    public function list(): array
    {
        $this->authorizer->authorize(CorePermissions::USERS_VIEW);

        return array_map(fn(User $u): array => ['user' => $u, 'roles' => $this->users->roleSlugs($u->id)], $this->users->all());
    }

    public function findByEmailOrUuid(string $identifier): User
    {
        $this->authorizer->authorize(CorePermissions::USERS_VIEW);
        $user = str_contains($identifier, '@') ? $this->users->findByEmail($identifier) : $this->users->findByUuid($identifier);

        return $user ?? throw ValidationException::single('user', 'users.error.not_found');
    }

    private function find(string $uuid): User
    {
        return $this->users->findByUuid($uuid) ?? throw ValidationException::single('user', 'users.error.not_found');
    }
}
