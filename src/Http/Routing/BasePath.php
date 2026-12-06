<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Supports installations in a sub-directory (https://example.com/portal/).
 * The base path is derived from the front controller's SCRIPT_NAME.
 */
final class BasePath
{
    public static function fromRequest(ServerRequestInterface $request): string
    {
        $script = $request->getServerParams()['SCRIPT_NAME'] ?? '';
        if (!is_string($script) || $script === '' || !str_ends_with($script, '.php')) {
            return '';
        }
        $dir = str_replace('\\', '/', dirname($script));

        return $dir === '/' || $dir === '.' ? '' : rtrim($dir, '/');
    }

    /**
     * Returns the request path relative to the base path ("/" at minimum).
     */
    public static function routePath(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();
        $path = $path === '' ? '/' : $path;
        $base = self::fromRequest($request);

        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
        }

        // Requests addressed to the front controller itself ("/index.php/...").
        if ($path === '/index.php' || str_starts_with($path, '/index.php/')) {
            $path = substr($path, strlen('/index.php'));
        }

        return $path === '' ? '/' : $path;
    }
}
