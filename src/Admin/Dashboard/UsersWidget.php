<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Admin\DashboardWidgetInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Number of users by status.
 */
final readonly class UsersWidget implements DashboardWidgetInterface
{
    public function __construct(private UserRepository $users) {}

    public function id(): string
    {
        return 'core.users';
    }

    public function titleKey(): string
    {
        return 'dashboard.users.title';
    }

    public function permission(): string
    {
        return CorePermissions::USERS_VIEW;
    }

    public function order(): int
    {
        return 40;
    }

    public function template(): string
    {
        return 'admin/widgets/users.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        $counts = $this->users->countByStatus();

        return ['counts' => ['active' => $counts['active'] ?? 0, 'invited' => $counts['invited'] ?? 0, 'suspended' => $counts['suspended'] ?? 0]];
    }
}
