<?php

declare(strict_types=1);

namespace Cms\Install\Http;

use Cms\Http\Exception\HttpException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\Install\InstallationState;
use Cms\Install\InstallState;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Before installation: everything except /install redirects to the installer.
 * After installation: /install answers 404, so the installer cannot be re-run.
 */
final readonly class InstallGuardMiddleware implements MiddlewareInterface
{
    public function __construct(private InstallationState $state, private Responses $responses) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = BasePath::routePath($request);
        $isInstaller = $path === '/install' || str_starts_with($path, '/install/');

        return match ($this->state->state()) {
            InstallState::Installed => $isInstaller ? throw new NotFoundHttpException() : $handler->handle($request),
            InstallState::NotInstalled => $isInstaller ? $handler->handle($request) : $this->toInstaller($request, $path),
            InstallState::LockMissing => throw new HttpException(503, 'The installation lock file is missing. The site operator must run "php bin/cms install:lock".'),
            InstallState::Unknown => throw new HttpException(503, 'The site is not available: the database cannot be reached.'),
        };
    }

    private function toInstaller(ServerRequestInterface $request, string $path): ResponseInterface
    {
        if (str_starts_with($path, '/api/') || $path === '/api') {
            throw new HttpException(503, 'The CMS is not installed yet.');
        }

        return $this->responses->redirect(BasePath::fromRequest($request) . '/install');
    }
}
