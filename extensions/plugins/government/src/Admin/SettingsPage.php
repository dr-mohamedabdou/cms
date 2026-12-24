<?php

declare(strict_types=1);

namespace CmsGovernment\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use CmsGovernment\FeedbackStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings, at /admin/ext/government (ADR-042): the currency
 * of fees, whether service pages ask "Was this page helpful?" and the
 * reasons offered after a no. Audited by the core as settings.updated.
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
            'feedback' => $settings->get('feedback') !== false,
            'reasons' => FeedbackStore::reasons($context),
        ];
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $values = [
                'currency' => strtoupper(trim($http->input($request, 'currency'))),
                'feedback' => $http->input($request, 'feedback') === '1',
                'reasons' => array_values(array_intersect(FeedbackStore::REASONS, $http->inputList($request, 'reasons'))),
            ];
            if ($values['currency'] !== '' && preg_match(self::CURRENCY, $values['currency']) !== 1) {
                $errors['currency'] = 'government.settings.currency_invalid';
            }
            if ($errors === []) {
                try {
                    $settings->save($values);
                    $http->flash($request, 'success', 'government.saved');

                    return $http->redirect($request, '/admin/ext/government');
                } catch (ValidationException $e) {
                    $errors = $e->errors;
                }
            }
        }
        $reasons = [];
        foreach (FeedbackStore::REASONS as $reason) {
            $reasons[] = ['value' => $reason, 'label' => $context->translate('government.reason.' . $reason)];
        }

        return $http->admin($request, '@government/admin/settings.html.twig', [
            'page_title' => 'government.settings.title',
            'values' => $values,
            'reasons' => $reasons,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
