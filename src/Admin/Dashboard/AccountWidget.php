<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The signed-in user's roles, two-factor status and last sign-in.
 */
final readonly class AccountWidget implements DashboardWidgetInterface
{
    public function __construct(private UserRepository $users, private RoleRepository $roles) {}

    public function id(): string
    {
        return 'core.account';
    }

    public function titleKey(): string
    {
        return 'dashboard.account.title';
    }

    public function permission(): string
    {
        return CorePermissions::ADMIN_ACCESS;
    }

    public function order(): int
    {
        return 10;
    }

    public function template(): string
    {
        return 'admin/widgets/account.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        $user = $request->getAttribute(RequestAttribute::USER);
        if (!$user instanceof User) {
            return [];
        }
        $slugs = $this->users->roleSlugs($user->id);

        return [
            'roles' => array_values(array_filter($this->roles->all(), static fn($role): bool => in_array($role->slug, $slugs, true))),
            'two_factor' => $user->hasTwoFactor(),
            'last_login' => $user->lastLoginAt,
        ];
    }
}
