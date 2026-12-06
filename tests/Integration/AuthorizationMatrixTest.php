<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\RbacPermissionChecker;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\Router;
use Cms\Tests\Support\AuthTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * Phase 4 exit criterion: every registered route, requested by every kind of
 * actor, is allowed or refused exactly as its declared permission says.
 *
 * A request counts as REFUSED when it is answered 401 or 403, or a browser is
 * sent to the sign-in page. Anything else (200, 303 elsewhere, 404 for the
 * closed installer, 410 for an unknown token, 422 for an empty form) means
 * the authorization layer let it through.
 */
#[CoversClass(RbacPermissionChecker::class)]
final class AuthorizationMatrixTest extends AuthTestCase
{
    /**
     * Default grants, written out independently of CorePermissions so that a
     * change to the defaults fails here and gets reviewed.
     *
     * @var array<string, list<string>>
     */
    private const array EXPECTED_GRANTS = [
        CorePermissions::ADMIN_ACCESS => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
        CorePermissions::USERS_VIEW => [SystemRoles::ADMINISTRATOR],
        CorePermissions::USERS_MANAGE => [SystemRoles::ADMINISTRATOR],
        CorePermissions::USERS_MANAGE_ROLES => [SystemRoles::ADMINISTRATOR],
        CorePermissions::ROLES_MANAGE => [],
        CorePermissions::SETTINGS_MANAGE => [SystemRoles::ADMINISTRATOR],
        CorePermissions::IDENTITY_MANAGE => [],
        CorePermissions::AUDIT_READ => [SystemRoles::ADMINISTRATOR],
    ];

    public function testEveryRouteAuthorizesEveryActorAsDeclared(): void
    {
        $actors = ['anonymous' => null, 'no roles' => $this->createUser('nobody@example.test')];
        foreach (array_keys(SystemRoles::definitions()) as $role) {
            $actors[$role] = $this->createUser($role . '@example.test', [$role], twoFactor: $role === SystemRoles::SUPER_ADMIN);
        }

        $routes = $this->app->make(Router::class)->routes();
        self::assertNotEmpty($routes);
        $failures = [];
        $checked = 0;
        foreach ($routes as $route) {
            foreach ($route->methods as $method) {
                foreach ($actors as $name => $user) {
                    $expected = $this->allowed($route, $user === null ? null : $name);
                    $response = $this->request($method, $route, $user);
                    $refused = $this->refused($response);
                    if ($refused === $expected) {
                        $failures[] = sprintf('%-6s %-44s %-12s expected %s, got %d %s', $method, $route->path, $name, $expected ? 'ALLOWED' : 'REFUSED', $response->getStatusCode(), $response->getHeaderLine('Location'));
                    }
                    if ($response->getStatusCode() >= 500) {
                        $failures[] = sprintf('%-6s %-44s %-12s server error %d', $method, $route->path, $name, $response->getStatusCode());
                    }
                    ++$checked;
                }
            }
        }

        self::assertSame([], $failures, "Authorization matrix mismatches:\n" . implode("\n", $failures));
        self::assertGreaterThan(100, $checked);
    }

    public function testTheExpectedGrantsCoverEveryCorePermission(): void
    {
        self::assertSame(
            array_map(static fn($d): string => $d->key, CorePermissions::definitions()),
            array_keys(self::EXPECTED_GRANTS),
        );
        foreach (CorePermissions::definitions() as $definition) {
            self::assertSame(self::EXPECTED_GRANTS[$definition->key], $definition->defaultRoles, $definition->key);
        }
    }

    /**
     * @param string|null $role null for anonymous, 'no roles' for a user without roles
     */
    private function allowed(Route $route, ?string $role): bool
    {
        return match ($route->permission) {
            Route::PUBLIC => true,
            Route::AUTHENTICATED => $role !== null,
            default => $role === SystemRoles::SUPER_ADMIN || in_array($role, self::EXPECTED_GRANTS[$route->permission] ?? [], true),
        };
    }

    private function refused(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [401, 403], true)
            || ($response->getStatusCode() === 303 && str_starts_with($response->getHeaderLine('Location'), '/login?next='));
    }

    private function request(string $method, Route $route, ?User $user): ResponseInterface
    {
        $client = $this->client();
        $token = $user === null ? $client->startSession() : $this->signIn($client, $user);
        $path = (string) preg_replace('/\{[a-z_]+:[^}]+\}\}?|\{[a-z_]+\}/', bin2hex(random_bytes(32)), $route->path);
        $request = $client->request($method, $path)->withHeader('Accept', 'text/html');
        if ($method !== 'GET') {
            $request = $request->withParsedBody(['_csrf' => $token]);
        }

        return $client->send($request);
    }
}
