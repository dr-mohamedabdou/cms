<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Contracts\Admin\DashboardWidgetProviderInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Application;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Dashboard widgets from every DashboardWidgetProviderInterface. Builds the
 * panels the current user may see; a widget that throws is shown as an error
 * panel and logged, so one broken widget cannot break the dashboard.
 */
final readonly class DashboardRegistry
{
    /**
     * @param list<DashboardWidgetInterface> $widgets
     */
    public function __construct(private array $widgets, private AuthorizerInterface $authorizer, private LoggerInterface $logger) {}

    public static function fromProviders(Application $app, AuthorizerInterface $authorizer, LoggerInterface $logger): self
    {
        $widgets = [];
        foreach ($app->providersImplementing(DashboardWidgetProviderInterface::class) as $provider) {
            foreach ($provider->dashboardWidgets() as $class) {
                $widgets[] = $app->make($class);
            }
        }

        return new self($widgets, $authorizer, $logger);
    }

    /**
     * @return list<array{id: string, title: string, template: string, data: array<string, mixed>, failed: bool}>
     */
    public function panels(ServerRequestInterface $request): array
    {
        $visible = array_filter($this->widgets, fn(DashboardWidgetInterface $w): bool => $this->authorizer->isAllowed($w->permission()));
        usort($visible, static fn(DashboardWidgetInterface $a, DashboardWidgetInterface $b): int => [$a->order(), $a->id()] <=> [$b->order(), $b->id()]);

        $panels = [];
        foreach ($visible as $widget) {
            try {
                $panels[] = ['id' => $widget->id(), 'title' => $widget->titleKey(), 'template' => $widget->template(), 'data' => $widget->data($request), 'failed' => false];
            } catch (\Throwable $e) {
                $this->logger->error('Dashboard widget {id} failed.', ['id' => $widget->id(), 'exception' => $e]);
                $panels[] = ['id' => $widget->id(), 'title' => $widget->titleKey(), 'template' => '', 'data' => [], 'failed' => true];
            }
        }

        return $panels;
    }
}
