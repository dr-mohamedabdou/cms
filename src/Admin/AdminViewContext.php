<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Auth\User\User;
use Cms\Contracts\View\ViewContextInterface;
use Cms\Http\RequestAttribute;
use Cms\Http\Routing\BasePath;
use Cms\Notification\NotificationRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Variables for the admin shell layout: the navigation and the number of
 * unread notifications. Empty for guests.
 */
final readonly class AdminViewContext implements ViewContextInterface
{
    public function __construct(private AdminMenu $menu, private NotificationRepository $notifications) {}

    public function context(ServerRequestInterface $request): array
    {
        $user = $request->getAttribute(RequestAttribute::USER);
        if (!$user instanceof User) {
            return ['admin_menu' => [], 'notifications_unread' => 0];
        }

        return [
            'admin_menu' => $this->menu->sections(BasePath::routePath($request)),
            'notifications_unread' => $this->notifications->unreadCount($user->id),
        ];
    }
}
