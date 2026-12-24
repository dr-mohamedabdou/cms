<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\AdvancedSeo;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\Router;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The authorization matrix (AuthorizationMatrixTest) for the advanced SEO module's
 * routes, which exist only while the module is active: every route, asked by
 * every kind of actor, is allowed or refused as its permission says.
 * Placeholders name nothing, so no request changes stored state.
 */
final class AdvancedSeoAuthorizationTest extends ExtensionTestCase
{
    /**
     * Default grants, written out independently of the module's Plugin class.
     *
     * @var array<string, list<string>>
     */
    private const array GRANTS = [
        'advanced_seo.manage' => [SystemRoles::ADMINISTRATOR],
        'redirects.manage' => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
    ];

    public function testEveryAdvancedSeoRouteAuthorizesEveryActorAsDeclared(): void
    {
        $this->placePlugin(self::MODULES . '/advanced-seo');
        $this->plugins()->install('advanced-seo');
        $this->plugins()->activate('advanced-seo');
        $this->next();
        $this->app->boot();

        $actors = ['anonymous' => null, 'no roles' => $this->createUser('nobody@example.test')];
        foreach (array_keys(SystemRoles::definitions()) as $role) {
            $actors[$role] = $this->createUser($role . '@example.test', [$role], twoFactor: $role === SystemRoles::SUPER_ADMIN);
        }
        $routes = array_filter($this->service(Router::class)->routes(), static fn(Route $r): bool => str_starts_with($r->path, '/admin/ext/advanced-seo'));
        self::assertCount(5, $routes);

        $failures = [];
        foreach ($routes as $route) {
            self::assertContains($route->permission, [...array_keys(self::GRANTS), Route::PUBLIC], $route->path);
            foreach ($route->methods as $method) {
                foreach ($actors as $name => $user) {
                    $client = $this->client();
                    $token = $user === null ? $client->startSession() : $this->signIn($client, $user);
                    $request = $client->request($method, str_replace(['{item}'], ['00000000-0000-4000-8000-000000000000'], $route->path))->withHeader('Accept', 'text/html');
                    if ($method !== 'GET') {
                        $request = $request->withParsedBody(['_csrf' => $token]);
                    }
                    $response = $client->send($request);
                    $expected = $route->permission === Route::PUBLIC || $name === SystemRoles::SUPER_ADMIN || in_array($name, self::GRANTS[$route->permission] ?? [], true);
                    if (self::refused($response) === $expected) {
                        $failures[] = sprintf('%s %s %s: expected %s, got %d', $method, $route->path, $name, $expected ? 'ALLOWED' : 'REFUSED', $response->getStatusCode());
                    }
                    if ($response->getStatusCode() >= 500) {
                        $failures[] = sprintf('%s %s %s: server error', $method, $route->path, $name);
                    }
                    $this->actAs(null);
                }
            }
        }

        self::assertSame([], $failures, implode("\n", $failures));
    }

    private static function refused(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [401, 403], true)
            || ($response->getStatusCode() === 303 && str_starts_with($response->getHeaderLine('Location'), '/login?next='));
    }
}
