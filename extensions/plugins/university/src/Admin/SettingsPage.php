<?php

declare(strict_types=1);

namespace CmsUniversity\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings, at /admin/ext/university (ADR-043): the currency
 * of tuition and whether tuition is shown. Audited by the core as
 * settings.updated.
 */
final class SettingsPage
{
    private const string CURRENCY = '/^[A-Z]{3}$/D';

    public function handle(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $settings = $context->settings();
        $currency = $settings->get('currency');
        $values = [
            'currency' => is_string($currency) ? $currency : '',
            'show_tuition' => $settings->get('show_tuition') !== false,
        ];
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $values = [
                'currency' => strtoupper(trim($http->input($request, 'currency'))),
                'show_tuition' => $http->input($request, 'show_tuition') === '1',
            ];
            if ($values['currency'] !== '' && preg_match(self::CURRENCY, $values['currency']) !== 1) {
                $errors['currency'] = 'university.settings.currency_invalid';
            }
            if ($errors === []) {
                try {
                    $settings->save($values);
                    $http->flash($request, 'success', 'university.saved');

                    return $http->redirect($request, '/admin/ext/university');
                } catch (ValidationException $e) {
                    $errors = $e->errors;
                }
            }
        }

        return $http->admin($request, '@university/admin/settings.html.twig', [
            'page_title' => 'university.settings.title',
            'values' => $values,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
