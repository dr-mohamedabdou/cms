<?php

declare(strict_types=1);

namespace Cms\Notification;

use Cms\Auth\User\UserRepository;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Psr\Log\LoggerInterface;

/**
 * Stores one notification row per recipient (ADR-024). Errors are logged and
 * swallowed: a notification must never undo the action that caused it.
 */
final readonly class DatabaseNotifier implements NotifierInterface
{
    /** Upper bound on recipients of one permission-wide notification. */
    private const int MAX_RECIPIENTS = 500;

    public function __construct(
        private NotificationRepository $notifications,
        private UserRepository $users,
        private LoggerInterface $logger,
    ) {}

    public function notifyUser(string $userUuid, Notification $notification): void
    {
        try {
            $user = $this->users->findByUuid($userUuid);
            if ($user !== null) {
                $this->notifications->insert($user->id, $notification);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not store notification {type}.', ['type' => $notification->type, 'exception' => $e]);
        }
    }

    public function notifyPermission(string $permission, Notification $notification): void
    {
        try {
            foreach (array_slice($this->users->idsHoldingPermission($permission), 0, self::MAX_RECIPIENTS) as $userId) {
                $this->notifications->insert($userId, $notification);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not store notification {type}.', ['type' => $notification->type, 'exception' => $e]);
        }
    }
}
