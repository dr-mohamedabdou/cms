<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Contracts\Validation\ValidationException;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * General site settings (core.site). SettingsService authorizes and audits.
 */
final readonly class SettingsController
{
    private const array FIELDS = ['name', 'base_url', 'timezone'];

    public function __construct(private AdminPage $page, private SettingsService $settings) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->settings->string(CoreSettings::SITE, $field);
        }

        return $this->form($request, $values);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->page->input($request, $field);
        }
        try {
            $this->settings->setMany(CoreSettings::SITE, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'settings.saved');

        return $this->page->redirect($request, '/admin/settings');
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $timezones = array_map(static fn(string $zone): array => ['value' => $zone, 'label' => $zone], \DateTimeZone::listIdentifiers());

        return $this->page->render($request, 'admin/settings.html.twig', [
            'page_title' => 'settings.title',
            'values' => $values,
            'errors' => $errors,
            'timezone_options' => $timezones,
        ], $status);
    }
}
