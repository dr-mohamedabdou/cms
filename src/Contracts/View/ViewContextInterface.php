<?php

declare(strict_types=1);

namespace Cms\Contracts\View;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Adds variables to every page rendered by the core page renderer, for
 * example the admin navigation or the unread-notification count.
 */
interface ViewContextInterface
{
    /**
     * Variables added to every template rendered for the request.
     *
     * @return array<string, mixed> variables; keys should be namespaced (e.g. "admin_menu")
     */
    public function context(ServerRequestInterface $request): array;
}
