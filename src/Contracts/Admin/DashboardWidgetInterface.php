<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

use Psr\Http\Message\ServerRequestInterface;

/**
 * A dashboard panel. It is rendered only for users who hold its permission;
 * a widget that fails is replaced by an error notice, never breaking the page.
 */
interface DashboardWidgetInterface
{
    public function id(): string;

    /** Translation key of the panel heading. */
    public function titleKey(): string;

    public function permission(): string;

    /** Lower numbers come first. */
    public function order(): int;

    /** Twig template that renders the panel body; receives the data() array as "widget". */
    public function template(): string;

    /**
     * @return array<string, mixed>
     */
    public function data(ServerRequestInterface $request): array;
}
