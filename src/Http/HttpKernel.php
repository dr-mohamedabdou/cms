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
use Psr\Log\LoggerInterface;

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
        $this->afterResponse($request, $response);
    }

    /**
     * Closes the connection when the server allows it, then runs the work
     * that asked to run after this response (ADR-030).
     */
    private function afterResponse(ServerRequestInterface $request, ResponseInterface $response): void
    {
        try {
            $pending = [];
            foreach ($this->app->providersImplementing(AfterResponseProviderInterface::class) as $provider) {
                foreach ($provider->afterResponse() as $class) {
                    $handler = $this->container->get($class);
                    if ($handler instanceof AfterResponseInterface && $handler->shouldRun($request, $response)) {
                        $pending[] = $handler;
                    }
                }
            }
            if ($pending === []) {
                return;
            }
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } else {
                while (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();
            }
            foreach ($pending as $handler) {
                $handler->run($request, $response);
            }
        } catch (\Throwable $e) {
            // The response is already sent: the failure can only be logged.
            try {
                $logger = $this->container->get(LoggerInterface::class);
                if ($logger instanceof LoggerInterface) {
                    $logger->error('After-response work failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
                }
            } catch (\Throwable) {
            }
        }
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
