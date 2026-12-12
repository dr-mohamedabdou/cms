<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRepository;
use Cms\StarterPack\StarterPackService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Offers the starter pack chosen during a web installation until it is
 * applied or dismissed (ADR-029), and links to System → Starter packs.
 */
final readonly class StarterPackWidget implements DashboardWidgetInterface
{
    public function __construct(private StarterPackService $packs, private ExtensionRepository $records) {}

    public function id(): string
    {
        return 'core.starter_packs';
    }

    public function titleKey(): string
    {
        return 'packs.title';
    }

    public function permission(): string
    {
        return ExtensionPermissions::MANAGE;
    }

    public function order(): int
    {
        return 25;
    }

    public function template(): string
    {
        return 'admin/widgets/starter-packs.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        return ['pending' => $this->packs->pending(), 'applied' => array_keys($this->records->all('starter_pack'))];
    }
}
