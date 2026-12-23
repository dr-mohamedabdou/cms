<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Http;

use Cms\Http\Exception\MethodNotAllowedHttpException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Routing\BasePath;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\Router;
use Cms\Testing\Support\TestApplication;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Route::class)]
#[CoversClass(RouteCollector::class)]
#[CoversClass(Router::class)]
#[CoversClass(BasePath::class)]
final class RoutingTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPermissions(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['content post'];
        yield 'uppercase' => ['Content.Post'];
        yield 'leading dot' => ['.content'];
    }

    #[DataProvider('invalidPermissions')]
    public function testRoutesRequireAValidPermission(string $permission): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Route(['GET'], '/x', 'Handler', $permission);
    }

    public function testRouteValidation(): void
    {
        $route = new Route(['get', 'GET'], '/x', [self::class, 'm'], 'content.post.publish', 'x');
        self::assertSame(['GET'], $route->methods);
        self::assertSame(self::class . '::m', $route->handlerDescription());
        self::assertFalse($route->isPublic());

        $this->expectException(\InvalidArgumentException::class);
        new Route(['TRACE'], '/x', 'H', 'public');
    }

    public function testGroupsPrefixPathsAndNamesMustBeUnique(): void
    {
        $collector = new RouteCollector();
        $collector->group('/admin', static function (RouteCollector $r): void {
            $r->get('/', 'Dashboard', permission: 'admin.access', name: 'admin.dashboard');
            $r->group('/users', static function (RouteCollector $r): void {
                $r->post('/{id:\d+}', 'Users', permission: 'users.manage');
            });
        });
        $collector->get('/after', 'After', permission: 'public');

        self::assertSame(['/admin', '/admin/users/{id:\d+}', '/after'], array_map(static fn(Route $r): string => $r->path, $collector->routes()));

        $this->expectException(\LogicException::class);
        $collector->get('/dup', 'X', permission: 'public', name: 'admin.dashboard');
    }

    public function testMatchingDecodesParameters(): void
    {
        $router = $this->router();
        $match = $router->match('GET', '/news/' . rawurlencode('خبر عاجل'));

        self::assertSame('news', $match->route->name);
        self::assertSame(['slug' => 'خبر عاجل'], $match->parameters);
    }

    public function testNotFoundAndMethodNotAllowed(): void
    {
        $router = $this->router();

        try {
            $router->match('DELETE', '/news/x');
            self::fail('Expected 405');
        } catch (MethodNotAllowedHttpException $e) {
            self::assertSame(['GET', 'HEAD'], $e->allowedMethods());
        }

        $this->expectException(NotFoundHttpException::class);
        $router->match('GET', '/missing');
    }

    public function testUrlGeneration(): void
    {
        $router = $this->router();

        self::assertSame('/news/a%20b', $router->path('news', ['slug' => 'a b']));
        self::assertSame('/users/42', $router->path('user', ['id' => 42]));
        self::assertTrue($router->has('news'));

        $this->expectException(\InvalidArgumentException::class);
        $router->path('news');
    }

    public function testCompiledRouteTableIsCachedPerSignature(): void
    {
        $dir = TestApplication::temporarySiteRoot() . '/storage/cache/routes';
        $this->router($dir)->match('GET', '/news/a');
        $files = glob($dir . '/routes-*.php') ?: [];
        self::assertCount(1, $files);

        // A cached table is reused…
        self::assertSame('news', $this->router($dir)->match('GET', '/news/b')->route->name);

        // …and a changed route table gets a new cache file instead of stale data.
        $collector = new RouteCollector();
        $collector->get('/other', 'H', permission: 'public', name: 'other');
        self::assertSame('other', (new Router($collector->routes(), $dir))->match('GET', '/other')->route->name);
        self::assertCount(2, glob($dir . '/routes-*.php') ?: []);
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('basePaths')]
    public function testBasePathDetection(string $uri, array $server, string $expected): void
    {
        self::assertSame($expected, BasePath::routePath(new ServerRequest('GET', $uri, [], null, '1.1', $server)));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function basePaths(): iterable
    {
        yield 'root install' => ['/news/x', ['SCRIPT_NAME' => '/index.php'], '/news/x'];
        yield 'subdirectory' => ['/portal/news/x', ['SCRIPT_NAME' => '/portal/index.php'], '/news/x'];
        yield 'subdirectory root' => ['/portal', ['SCRIPT_NAME' => '/portal/index.php'], '/'];
        yield 'similar prefix is not stripped' => ['/portalx/news', ['SCRIPT_NAME' => '/portal/index.php'], '/portalx/news'];
        yield 'front controller in path' => ['/index.php/news', ['SCRIPT_NAME' => '/index.php'], '/news'];
        yield 'no script name' => ['/news', [], '/news'];
    }

    private function router(?string $cacheDir = null): Router
    {
        $collector = new RouteCollector();
        $collector->get('/news/{slug}', 'News', permission: 'public', name: 'news');
        $collector->get('/users/{id:\d+}', 'User', permission: 'users.view', name: 'user');

        return new Router($collector->routes(), $cacheDir);
    }
}
