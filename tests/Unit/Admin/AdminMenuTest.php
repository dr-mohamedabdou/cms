<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Admin;

use Cms\Admin\AdminMenu;
use Cms\Contracts\Admin\AdminMenuItem;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Http\Routing\Route;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdminMenu::class)]
#[CoversClass(AdminMenuItem::class)]
final class AdminMenuTest extends TestCase
{
    public function testFiltersByPermissionOrdersSectionsAndMarksTheLongestMatch(): void
    {
        $menu = new AdminMenu([
            new AdminMenuItem('x.audit', 'admin.menu.audit', '/admin/audit', 'audit.read', AdminMenuItem::SECTION_SYSTEM, 10),
            new AdminMenuItem('x.users', 'admin.menu.users', '/admin/users', 'users.view', AdminMenuItem::SECTION_USERS, 10),
            new AdminMenuItem('x.roles', 'admin.menu.roles', '/admin/roles', 'roles.manage', AdminMenuItem::SECTION_USERS, 20),
            new AdminMenuItem('x.dash', 'admin.menu.dashboard', '/admin', Route::AUTHENTICATED, AdminMenuItem::SECTION_MAIN, 10),
            new AdminMenuItem('plugin.forms', 'forms.menu', '/admin/forms', Route::AUTHENTICATED, 'forms', 10),
        ], self::authorizer(['users.view', 'audit.read']));

        $sections = $menu->sections('/admin/users/0b1c/roles');

        self::assertSame(['main', 'users', 'system', 'forms'], array_column($sections, 'key'), 'Built-in sections first, extensions after');
        self::assertSame(['x.users'], array_map(static fn(array $e): string => $e['item']->id, $sections[1]['items']), 'Items without permission are hidden');
        self::assertTrue($sections[1]['items'][0]['current']);
        self::assertFalse($sections[0]['items'][0]['current'], 'The dashboard is current only on /admin itself');
        self::assertTrue($menu->sections('/admin')[0]['items'][0]['current']);
    }

    public function testRejectsInvalidItems(): void
    {
        foreach ([['bad id!', '/admin/x', 'main'], ['ok', 'https://evil.test/', 'main'], ['ok', '/admin/x', 'Bad Section']] as [$id, $path, $section]) {
            try {
                new AdminMenuItem($id, 'k', $path, 'p', $section, 1);
                self::fail("Accepted {$id} {$path} {$section}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param list<string> $granted
     */
    private static function authorizer(array $granted): AuthorizerInterface
    {
        return new class ($granted) implements AuthorizerInterface {
            /** @param list<string> $granted */
            public function __construct(private array $granted) {}

            public function authorize(string $permission): void
            {
                if (!$this->isAllowed($permission)) {
                    throw new AuthorizationException($permission);
                }
            }

            public function isAllowed(string $permission): bool
            {
                return in_array($permission, $this->granted, true);
            }
        };
    }
}
