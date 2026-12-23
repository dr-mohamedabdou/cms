<?php

declare(strict_types=1);

namespace Fixture\Visiting;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Uses the visitor and download APIs (ADR-033) from public and admin routes. */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission('visiting.export', ['en' => 'Export'], false, ['administrator']);
        $plugin->publicRoute(['GET'], '', [self::class, 'show']);
        $plugin->publicRoute(['POST'], '/keep', [self::class, 'keep']);
        $plugin->adminRoute(['GET'], '/export', [self::class, 'export'], 'visiting.export');
    }

    public function boot(PluginContext $context): void {}

    public function show(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $visitor = $context->visitor();

        return $context->http()->json([
            'active' => $visitor->active(),
            'path' => $visitor->path(),
            'url' => $visitor->url('/visiting/keep'),
            'token' => $visitor->csrfToken(),
            'kept' => $visitor->pull('message'),
            'again' => $visitor->get('message'),
            'q' => $visitor->query('q'),
            'letter' => $visitor->query('letter'),
        ]);
    }

    public function keep(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $visitor = $context->visitor();
        if (!$visitor->attempt('keep', 2, 600)) {
            return $http->json(['allowed' => false], 429);
        }
        $visitor->put('message', ['text' => $http->input($request, 'text'), 'tags' => $http->inputList($request, 'tags')]);

        return $http->redirect($request, '/visiting');
    }

    public function export(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $context->http()->download('../report "2026".csv', 'text/csv; charset=utf-8', "a,b\n1,2\n");
    }
}
