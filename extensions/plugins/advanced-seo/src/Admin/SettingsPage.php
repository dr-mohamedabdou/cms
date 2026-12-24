<?php

declare(strict_types=1);

namespace CmsAdvancedSeo\Admin;

use Cms\Extension\Api\PluginContext;
use CmsAdvancedSeo\Head;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings (ADR-041), at /admin/ext/advanced-seo: the search
 * engines' site-verification codes. Audited by the core as settings.updated.
 */
final class SettingsPage
{
    public const string PATH = '/admin/ext/advanced-seo';

    public function handle(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $values = [];
        foreach (array_keys(Head::VERIFICATION) as $engine) {
            $value = $context->settings()->get('verify_' . $engine);
            $values['verify_' . $engine] = is_string($value) ? $value : '';
        }
        $errors = [];
        if ($request->getMethod() === 'POST') {
            foreach (array_keys($values) as $key) {
                $values[$key] = trim($http->input($request, $key));
                if ($values[$key] !== '' && preg_match(Head::CODE, $values[$key]) !== 1) {
                    $errors[$key] = 'advanced-seo.settings.code_invalid';
                }
            }
            if ($errors === []) {
                $context->settings()->save($values);
                $http->flash($request, 'success', 'advanced-seo.settings.saved');

                return $http->redirect($request, self::PATH);
            }
        }

        return $http->admin($request, '@advanced-seo/admin/settings.html.twig', [
            'page_title' => 'advanced-seo.settings.title',
            'values' => $values,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
