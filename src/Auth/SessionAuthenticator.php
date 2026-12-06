<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Session\Session;

/**
 * Resolves the signed-in user from a session. Kept separate from
 * AuthenticationService so that every request does not build the sign-in
 * machinery (mailer, encrypter) just to read the session.
 */
final readonly class SessionAuthenticator
{
    public const string SESSION_USER = 'auth.user';
    public const string SESSION_FINGERPRINT = 'auth.fp';

    public function __construct(private UserRepository $users) {}

    /**
     * The signed-in user, or null. A session whose user was suspended or
     * deleted, or changed their password elsewhere, is ended.
     */
    public function user(Session $session): ?User
    {
        $uuid = $session->get(self::SESSION_USER);
        if (!is_string($uuid)) {
            return null;
        }
        $user = $this->users->findByUuid($uuid);
        $fingerprint = $session->get(self::SESSION_FINGERPRINT);
        if ($user === null || $user->status !== UserStatus::Active
            || !is_string($fingerprint) || !hash_equals($user->sessionFingerprint(), $fingerprint)) {
            $session->invalidate();

            return null;
        }

        return $user;
    }
}
