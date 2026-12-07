<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Activates themes (`themes.manage`, ADR-027). Only a valid theme whose
 * parent is valid can be activated; its assets are published first.
 */
final readonly class ThemeService
{
    public function __construct(
        private ThemeRegistry $themes,
        private AssetPublisher $assets,
        private SettingsService $settings,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @throws ValidationException
     */
    public function activate(string $slug): ThemeChain
    {
        $this->authorizer->authorize(ThemePermissions::MANAGE);
        $chain = $this->themes->chain($slug) ?? throw ValidationException::single('theme', 'validation.theme.invalid');
        $this->assets->publish($chain);
        $previous = $this->themes->activeSlug();
        $this->settings->setMany(CoreSettings::SITE, ['active_theme' => $slug], ThemePermissions::MANAGE);
        $this->audit->record('theme.activated', 'theme', $slug, ['previous' => $previous, 'version' => $chain->theme()->version]);
        $this->events->dispatch(new FrontendChanged('theme'));

        return $chain;
    }
}
