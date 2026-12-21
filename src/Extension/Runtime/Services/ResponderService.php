<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Auth\Http\AuthPage;
use Cms\Extension\Api\Http\Responder;
use Cms\Foundation\Application;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment;

/**
 * @internal
 */
final readonly class ResponderService implements Responder
{
    public function __construct(private string $slug, private Application $app) {}

    public function admin(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        return $this->app->make(AuthPage::class)->render($request, $this->template($template), $context, $status);
    }

    public function render(string $template, array $context = []): string
    {
        return $this->app->make(Environment::class)->render($this->template($template), $context);
    }

    public function json(array $data, int $status = 200): ResponseInterface
    {
        return $this->app->make(Responses::class)->json($data, $status);
    }

    public function html(string $html, int $status = 200): ResponseInterface
    {
        return $this->app->make(Responses::class)->html($html, $status);
    }

    public function redirect(ServerRequestInterface $request, string $path, int $status = 303): ResponseInterface
    {
        if (preg_match('#^/(?![/\\\\])[^\s\\\\]{0,2000}$#D', $path) !== 1) {
            throw new \InvalidArgumentException('Redirects must go to a site-relative path.');
        }

        return $this->app->make(Responses::class)->redirect(BasePath::fromRequest($request) . $path, $status);
    }

    public function flash(ServerRequestInterface $request, string $level, string $key): void
    {
        if (!in_array($level, ['success', 'info', 'warning', 'danger'], true)) {
            throw new \InvalidArgumentException('Invalid flash level.');
        }
        $this->app->make(AuthPage::class)->session($request)->flash($level, $key);
    }

    public function input(ServerRequestInterface $request, string $name): string
    {
        $body = $request->getParsedBody();
        $value = is_array($body) && array_key_exists($name, $body) ? $body[$name] : ($request->getQueryParams()[$name] ?? '');

        return is_string($value) ? $value : '';
    }

    public function inputList(ServerRequestInterface $request, string $name): array
    {
        $body = $request->getParsedBody();
        $value = is_array($body) && array_key_exists($name, $body) ? $body[$name] : ($request->getQueryParams()[$name] ?? []);

        return is_array($value) ? array_slice(array_values(array_filter($value, 'is_string')), 0, 100) : [];
    }

    public function download(string $filename, string $contentType, string $body): ResponseInterface
    {
        if (preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+(; ?charset=[a-z0-9_-]+)?$#Di', $contentType) !== 1) {
            throw new \InvalidArgumentException('Invalid content type.');
        }
        $name = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename), '.-');
        $name = $name === '' ? 'download' : mb_substr($name, 0, 120);

        return $this->app->make(Responses::class)->text($body)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }

    public function parameter(ServerRequestInterface $request, string $name): string
    {
        $value = $request->getAttribute($name);

        return is_string($value) ? $value : '';
    }

    /** Plugins render their own templates, and core layouts they extend. */
    private function template(string $template): string
    {
        if (!str_starts_with($template, '@' . $this->slug . '/')) {
            throw new \InvalidArgumentException(sprintf('Plugin templates are named "@%s/…".', $this->slug));
        }

        return $template;
    }
}
