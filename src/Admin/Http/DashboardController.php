<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Admin\Dashboard\DashboardRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class DashboardController
{
    public function __construct(private AdminPage $page, private DashboardRegistry $dashboard) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/dashboard.html.twig', [
            'page_title' => 'dashboard.title',
            'panels' => $this->dashboard->panels($request),
        ]);
    }
}
