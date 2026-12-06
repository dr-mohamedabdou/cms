<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Token\TokenType;
use Cms\Auth\Token\UserTokens;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserService;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Security\ActorContext;

/**
 * Invitations: the account is created without a password (status "invited")
 * and the invitee chooses one through a 7-day single-use link.
 */
final readonly class InvitationService
{
    public function __construct(
        private UserService $userService,
        private UserRepository $users,
        private UserTokens $tokens,
        private AuthMailer $mailer,
        private PasswordHasher $hasher,
        private PasswordPolicy $passwords,
        private AuditLoggerInterface $audit,
        private ActorContext $actors,
        private NotifierInterface $notifier,
        private AuthorizerInterface $authorizer,
    ) {}

    /**
     * @param list<string> $roles
     *
     * @return array{user: User, url: string, sent: bool} the URL is for operators when mail is not configured
     */
    public function invite(string $email, string $displayName, array $roles, string $locale = 'en'): array
    {
        // UserService::create authorizes users.manage (and users.manage_roles for roles).
        $user = $this->userService->create($email, $displayName, null, $roles, $locale);
        $token = $this->tokens->issue($user->id, TokenType::Invite);
        $sent = $this->mailer->invitation($user, $token, $this->actors->actor()->label);
        $this->audit->record('user.invited', 'user', $user->uuid, ['mail_sent' => $sent]);

        return ['user' => $user, 'url' => $this->mailer->invitationUrl($token), 'sent' => $sent];
    }

    /**
     * Sends a new invitation link to a user who has not accepted yet; earlier
     * links stop working.
     *
     * @return array{url: string, sent: bool}
     *
     * @throws ValidationException when the user is not waiting for an invitation
     */
    public function resend(string $uuid): array
    {
        $this->authorizer->authorize(CorePermissions::USERS_MANAGE);
        $user = $this->users->findByUuid($uuid) ?? throw ValidationException::single('user', 'users.error.not_found');
        if ($user->status !== UserStatus::Invited) {
            throw ValidationException::single('user', 'users.error.not_invited');
        }
        $this->tokens->revokeAll($user->id, TokenType::Invite);
        $token = $this->tokens->issue($user->id, TokenType::Invite);
        $sent = $this->mailer->invitation($user, $token, $this->actors->actor()->label);
        $this->audit->record('user.invite_resent', 'user', $user->uuid, ['mail_sent' => $sent]);

        return ['url' => $this->mailer->invitationUrl($token), 'sent' => $sent];
    }

    public function pendingUser(string $token): ?User
    {
        $userId = $this->tokens->peek($token, TokenType::Invite);
        $user = $userId === null ? null : $this->users->findById($userId);

        return $user !== null && $user->status === UserStatus::Invited ? $user : null;
    }

    public function accept(string $token, #[\SensitiveParameter] string $password): User
    {
        $user = $this->pendingUser($token) ?? throw ValidationException::single('token', 'invite.error.invalid_token');
        $problem = $this->passwords->problem($password, [$user->email, $user->displayName]);
        if ($problem !== null) {
            throw ValidationException::single('password', $problem);
        }
        if ($this->tokens->consume($token, TokenType::Invite) !== $user->id) {
            throw ValidationException::single('token', 'invite.error.invalid_token');
        }
        $this->users->setPassword($user->id, $this->hasher->hash($password));
        $this->users->update($user->id, ['status' => UserStatus::Active->value]);
        $this->audit->record('user.invite_accepted', 'user', $user->uuid);
        $this->notifier->notifyPermission(CorePermissions::USERS_MANAGE, new Notification(
            'user.invite_accepted',
            Notification::SUCCESS,
            ['name' => $user->displayName, 'email' => $user->email],
            '/admin/users/' . $user->uuid,
        ));

        return $this->users->findById($user->id) ?? $user;
    }
}
