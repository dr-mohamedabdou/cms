<?php

declare(strict_types=1);

namespace Cms\Admin\Dashboard;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Admin\DashboardWidgetInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\I18n\LanguageRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Site facts: name, address, languages, timezone, environment, installation ID.
 */
final readonly class SiteWidget implements DashboardWidgetInterface
{
    public function __construct(private SiteContext $site, private LanguageRepository $languages) {}

    public function id(): string
    {
        return 'core.site';
    }

    public function titleKey(): string
    {
        return 'dashboard.site.title';
    }

    public function permission(): string
    {
        return CorePermissions::ADMIN_ACCESS;
    }

    public function order(): int
    {
        return 20;
    }

    public function template(): string
    {
        return 'admin/widgets/site.html.twig';
    }

    public function data(ServerRequestInterface $request): array
    {
        return [
            'site' => $this->site,
            'languages' => $this->languages->enabled(),
        ];
    }
}
