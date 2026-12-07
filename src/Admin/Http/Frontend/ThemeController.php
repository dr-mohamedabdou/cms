<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Frontend;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Media\MediaRepository;
use Cms\Theme\ThemeChain;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeService;
use Cms\Theme\ThemeSetting;
use Cms\Theme\ThemeSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Themes and their settings (`themes.manage`, ADR-027). Activating a theme
 * changes the whole public site, so it asks for the password again.
 */
final readonly class ThemeController
{
    public function __construct(
        private AdminPage $page,
        private ThemeRegistry $themes,
        private ThemeService $service,
        private ThemeSettingsService $settings,
        private MediaRepository $media,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $active = $this->themes->activeSlug();
        $list = [];
        foreach ($this->themes->all() as $slug => $entry) {
            $theme = $entry['manifest'];
            $list[] = [
                'slug' => $slug,
                'valid' => $theme !== null,
                'active' => $slug === $active,
                'name' => $theme === null ? $slug : self::label($theme->name, $locale, $slug),
                'description' => $theme === null ? '' : self::label($theme->description, $locale, ''),
                'version' => $theme->version ?? '',
                'author' => $theme->author ?? '',
                'parent' => $theme?->parent,
                'has_settings' => $theme !== null && $this->themes->chain($slug)?->settings() !== [],
                'errors' => array_map(fn(array $error): string => $this->translator->translate($error[0], $error[1], $locale), $entry['errors']),
            ];
        }
        usort($list, static fn(array $a, array $b): int => [$b['active'], $a['name']] <=> [$a['active'], $b['name']]);

        return $this->page->render($request, 'admin/themes/index.html.twig', [
            'page_title' => 'themes.title',
            'themes' => $list,
            'active_missing' => $this->themes->active() === null,
            'active_slug' => $active,
        ]);
    }

    public function activate(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, '/admin/themes')) !== null) {
            return $redirect;
        }
        try {
            $chain = $this->service->activate($this->page->parameter($request, 'theme'));
        } catch (ValidationException) {
            throw new NotFoundHttpException();
        }
        $this->page->flash($request, 'success', 'themes.activated', ['name' => self::label($chain->theme()->name, $this->page->locale($request), $chain->slug())]);

        return $this->page->redirect($request, '/admin/themes');
    }

    public function settings(ServerRequestInterface $request): ResponseInterface
    {
        $chain = $this->chain($request);

        return $this->settingsPage($request, $chain, $this->settings->values($chain));
    }

    public function saveSettings(ServerRequestInterface $request): ResponseInterface
    {
        $chain = $this->chain($request);
        $input = [];
        foreach ($chain->settings() as $key => $setting) {
            $input[$key] = $this->page->input($request, $key);
        }
        try {
            $this->settings->save($chain->slug(), $input);
        } catch (ValidationException $e) {
            return $this->settingsPage($request, $chain, $input, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'themes.settings.saved');

        return $this->page->redirect($request, '/admin/themes/' . $chain->slug() . '/settings');
    }

    /**
     * @param array<string, string|bool> $values
     * @param array<string, string> $errors
     */
    private function settingsPage(ServerRequestInterface $request, ThemeChain $chain, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $name = self::label($chain->theme()->name, $locale, $chain->slug());
        $widgets = [];
        $labels = [];
        foreach ($chain->settings() as $key => $setting) {
            $value = $values[$key] ?? $setting->default;
            $widgets[] = $this->widget($setting, $value, $errors[$key] ?? null, $locale);
            $labels[$key] = self::label($setting->label, $locale, $key);
        }

        return $this->page->render($request, 'admin/themes/settings.html.twig', [
            'heading' => $this->translator->translate('themes.settings.title', ['name' => $name], $locale),
            'theme' => ['slug' => $chain->slug(), 'name' => $name],
            'widgets' => $widgets,
            'labels' => $labels,
            'errors' => $errors,
            'breadcrumbs' => [
                ['label' => $this->translator->translate('themes.title', [], $locale), 'path' => '/admin/themes'],
                ['label' => $name, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function widget(ThemeSetting $setting, string|bool $value, ?string $error, string $locale): array
    {
        $options = [];
        foreach ($setting->options as $option => $labels) {
            $options[] = ['value' => $option, 'label' => self::label($labels, $locale, $option)];
        }
        $media = [];
        if ($setting->type === 'media' && is_string($value) && $value !== '') {
            foreach ($this->media->findMany([$value]) as $item) {
                $media[] = ['title' => $item->title($locale, $item->originalName), 'thumb' => null];
            }
        }

        return [
            'key' => $setting->key,
            'type' => $setting->type,
            'label' => self::label($setting->label, $locale, $setting->key),
            'help' => self::label($setting->help, $locale, ''),
            'value' => $value,
            'options' => $options,
            'max_length' => $setting->maxLength,
            'error' => $error,
            'media' => $media,
        ];
    }

    private function chain(ServerRequestInterface $request): ThemeChain
    {
        $chain = $this->themes->chain($this->page->parameter($request, 'theme'));
        if ($chain === null || $chain->settings() === []) {
            throw new NotFoundHttpException();
        }

        return $chain;
    }

    /**
     * @param array<string, string> $labels
     */
    private static function label(array $labels, string $locale, string $fallback): string
    {
        return $labels[$locale] ?? $labels['en'] ?? (reset($labels) ?: $fallback);
    }
}
