<?php

declare(strict_types=1);

namespace Cms\Admin;

use Cms\Auth\User\User;
use Cms\Contracts\View\ViewContextInterface;
use Cms\Extension\Runtime\SafeMode;
use Cms\Http\RequestAttribute;
use Cms\Http\Routing\BasePath;
use Cms\Notification\NotificationRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Variables for the admin shell layout: the navigation, the number of
 * unread notifications and whether safe mode is on. Empty for guests.
 */
final readonly class AdminViewContext implements ViewContextInterface
{
    public function __construct(private AdminMenu $menu, private NotificationRepository $notifications, private SafeMode $safeMode) {}

    public function context(ServerRequestInterface $request): array
    {
        $user = $request->getAttribute(RequestAttribute::USER);
        if (!$user instanceof User) {
            return ['admin_menu' => [], 'notifications_unread' => 0, 'safe_mode' => false];
        }

        return [
            'admin_menu' => $this->menu->sections(BasePath::routePath($request)),
            'notifications_unread' => $this->notifications->unreadCount($user->id),
            'safe_mode' => $this->safeMode->enabled(),
        ];
    }
}
