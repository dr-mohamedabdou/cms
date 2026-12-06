<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Audit\AuditReader;
use Cms\Contracts\Admin\DashboardWidgetInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The latest audit-log entries.
 */
final readonly class ActivityWidget implements DashboardWidgetInterface
{
    public function __construct(private AuditReader $audit) {}

    public function id(): string
    {
        return 'core.activity';
    }

    public function titleKey(): string
    {
        return 'dashboard.activity.title';
    }

    public function permission(): string
    {
        return AuditReader::PERMISSION;
    }

    public function order(): int
    {
        return 50;
    }

    public function template(): string
    {
        return 'admin/widgets/activity.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        return ['entries' => $this->audit->page('', '', 8, 0)['entries']];
    }
}
