<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Api;

use Cms\Admin\Http\AdminPage;
use Cms\Api\ApiSettings;
use Cms\Contracts\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /admin/settings/api: anonymous reading, the write switch and the rate
 * limit of the content API. Switching writes on needs a recent password.
 */
final readonly class ApiSettingsController
{
    public function __construct(private AdminPage $page, private ApiSettings $settings) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, [
            'anonymous_read' => $this->settings->anonymousRead() ? '1' : '',
            'write_enabled' => $this->settings->writeEnabled() ? '1' : '',
            'rate_limit' => (string) $this->settings->rateLimit(),
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, '/admin/settings/api')) !== null) {
            return $sudo;
        }
        $values = [
            'anonymous_read' => $this->page->input($request, 'anonymous_read') === '1' ? '1' : '',
            'write_enabled' => $this->page->input($request, 'write_enabled') === '1' ? '1' : '',
            'rate_limit' => $this->page->input($request, 'rate_limit'),
        ];
        try {
            $this->settings->save($values['anonymous_read'] === '1', $values['write_enabled'] === '1', $values['rate_limit']);
        } catch (ValidationException $e) {
            return $this->form($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'api.settings.saved');

        return $this->page->redirect($request, '/admin/settings/api');
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        return $this->page->render($request, 'admin/settings/api.html.twig', [
            'page_title' => 'api.settings.title',
            'values' => $values,
            'errors' => $errors,
            'min_rate' => ApiSettings::MIN_RATE_LIMIT,
            'max_rate' => ApiSettings::MAX_RATE_LIMIT,
        ], $status);
    }
}
