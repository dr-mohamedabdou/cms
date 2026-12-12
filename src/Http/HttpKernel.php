<?php

declare(strict_types=1);

namespace Cms\Http;

use Cms\Foundation\Application;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Response\ResponseEmitter;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 HTTP kernel: runs the middleware stack (outermost first) and finally the
 * route dispatcher. Middleware instances are resolved lazily from the container.
 */
final class HttpKernel implements RequestHandlerInterface
{
    public function __construct(
        private readonly Application $app,
        private readonly ContainerInterface $container,
        private readonly MiddlewareStack $stack,
        private readonly RouteDispatcher $dispatcher,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->app->boot();

        return $this->pipeline($this->stack->all())->handle($request);
    }

    /**
     * Handles the current PHP request and sends the response.
     */
    public function run(?ServerRequestInterface $request = null): void
    {
        $request ??= ServerRequestFactory::fromGlobals();
        $response = $this->handle($request);
        (new ResponseEmitter())->emit($response, $request->getMethod() !== 'HEAD');
    }

    /**
     * @param list<class-string<MiddlewareInterface>> $middleware
     */
    private function pipeline(array $middleware): RequestHandlerInterface
    {
        $handler = $this->dispatcher;
        foreach (array_reverse($middleware) as $class) {
            $handler = new class ($this->container, $class, $handler) implements RequestHandlerInterface {
                /**
                 * @param class-string<MiddlewareInterface> $class
                 */
                public function __construct(
                    private readonly ContainerInterface $container,
                    private readonly string $class,
                    private readonly RequestHandlerInterface $next,
                ) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    $middleware = $this->container->get($this->class);
                    if (!$middleware instanceof MiddlewareInterface) {
                        throw new \LogicException(sprintf('"%s" is not a PSR-15 middleware.', $this->class));
                    }

                    return $middleware->process($request, $this->next);
                }
            };
        }

        return $handler;
    }
}
