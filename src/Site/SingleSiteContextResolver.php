<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Site\SiteContextResolverInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Config\Config;
use Cms\I18n\Language;
use Cms\I18n\LanguageRepository;
use Cms\Platform\Identity\IdentityRepository;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Release 1 resolver: one installation, one site (ADR-004). Builds the context
 * from core.site settings, the languages table and the installation identity,
 * once per process.
 * Before installation it returns a context built from config only.
 */
final class SingleSiteContextResolver implements SiteContextResolverInterface
{
    private ?SiteContext $context = null;

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly SettingsService $settings,
        private readonly IdentityRepository $identities,
        private readonly LanguageRepository $languages,
    ) {}

    public function resolve(?ServerRequestInterface $request = null): SiteContext
    {
        return $this->context ??= $this->app->isInstalled() ? $this->fromSettings() : $this->beforeInstallation();
    }

    private function fromSettings(): SiteContext
    {
        $default = $this->languages->default()->code ?? 'en';
        // Default language first.
        $languages = array_values(array_unique([$default, ...array_map(static fn(Language $l): string => $l->code, $this->languages->enabled())]));

        return new SiteContext(
            $this->settings->string(CoreSettings::SITE, 'name'),
            $this->settings->string(CoreSettings::SITE, 'base_url'),
            $default,
            $languages,
            $this->settings->string(CoreSettings::SITE, 'timezone'),
            $this->settings->string(CoreSettings::SITE, 'active_theme'),
            $this->identities->find()?->uuid,
            $this->app->environment()->value,
        );
    }

    private function beforeInstallation(): SiteContext
    {
        $config = $this->config;

        return new SiteContext(
            $config->string('app.name', 'CMS'),
            $config->string('app.url', 'http://localhost'),
            'en',
            ['en', 'ar'],
            'UTC',
            'default',
            null,
            $this->app->environment()->value,
        );
    }
}
