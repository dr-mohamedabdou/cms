<?php

declare(strict_types=1);

namespace Cms\Maintenance;

use Cms\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Answers 503 with Retry-After while maintenance mode is on, except for the
 * client IPs allowed by "bin/cms down --allow=IP".
 */
final readonly class MaintenanceMiddleware implements MiddlewareInterface
{
    public function __construct(private MaintenanceMode $mode) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->mode->isActive()) {
            $ip = $request->getServerParams()['REMOTE_ADDR'] ?? '';
            if (!is_string($ip) || !$this->mode->allows($ip)) {
                throw new HttpException(503, 'The site is under maintenance. Please try again shortly.', ['Retry-After' => (string) $this->mode->retryAfter()]);
            }
        }

        return $handler->handle($request);
    }
}
