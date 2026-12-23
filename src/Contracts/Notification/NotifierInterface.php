<?php

declare(strict_types=1);

namespace Cms\Contracts\Notification;

/**
 * Sends in-app notifications (ADR-024). Failures are logged and never thrown,
 * so a notification can never break the action that triggered it.
 */
interface NotifierInterface
{
    /**
     * Notifies one user, by UUID.
     *
     * @param string $userUuid recipient
     */
    public function notifyUser(string $userUuid, Notification $notification): void;

    /**
     * Notifies every active user who holds the permission (super administrators included).
     */
    public function notifyPermission(string $permission, Notification $notification): void;
}
