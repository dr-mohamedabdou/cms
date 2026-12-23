<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Http;

use Cms\Auth\Http\AuthenticationMiddleware;
use Cms\Http\Middleware\AuthorizationMiddleware;
use Cms\Http\Middleware\ErrorHandlerMiddleware;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Middleware\RequestIdMiddleware;
use Cms\Http\Middleware\RoutingMiddleware;
use Cms\Http\Middleware\SecurityHeadersMiddleware;
use Cms\Http\Response\Responses;
use Cms\Install\Http\InstallGuardMiddleware;
use Cms\Maintenance\MaintenanceMiddleware;
use Cms\Session\CsrfMiddleware;
use Cms\Session\SessionMiddleware;
use Cms\Site\SiteContextMiddleware;
use Cms\Testing\Support\TestApplication;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MiddlewareStack::class)]
#[CoversClass(Responses::class)]
final class MiddlewareStackTest extends TestCase
{
    public function testCoreMiddlewareRunsInTheDocumentedOrder(): void
    {
        $stack = TestApplication::create()->make(MiddlewareStack::class);

        self::assertSame([
            RequestIdMiddleware::class,
            SecurityHeadersMiddleware::class,
            ErrorHandlerMiddleware::class,
            MaintenanceMiddleware::class,
            InstallGuardMiddleware::class,
            SiteContextMiddleware::class,
            \Cms\Frontend\PageCacheMiddleware::class,
            SessionMiddleware::class,
            CsrfMiddleware::class,
            AuthenticationMiddleware::class,
            RoutingMiddleware::class,
            \Cms\Api\Http\ApiAuthenticationMiddleware::class,
            \Cms\Management\Http\ManagementMiddleware::class,
            AuthorizationMiddleware::class,
        ], $stack->all());
    }

    public function testEqualPrioritiesKeepRegistrationOrderAndDuplicatesAreRejected(): void
    {
        $stack = new MiddlewareStack();
        $stack->add(RoutingMiddleware::class, 10);
        $stack->add(AuthorizationMiddleware::class, 10);
        $stack->add(RequestIdMiddleware::class, 20);

        self::assertSame([RequestIdMiddleware::class, RoutingMiddleware::class, AuthorizationMiddleware::class], $stack->all());

        $this->expectException(\LogicException::class);
        $stack->add(RoutingMiddleware::class, 5);
    }

    public function testRedirectsRejectHeaderInjection(): void
    {
        $responses = new Responses(new Psr17Factory(), new Psr17Factory());
        self::assertSame('/ok', $responses->redirect('/ok')->getHeaderLine('Location'));

        $this->expectException(\InvalidArgumentException::class);
        $responses->redirect("/x\r\nSet-Cookie: a=b");
    }
}
