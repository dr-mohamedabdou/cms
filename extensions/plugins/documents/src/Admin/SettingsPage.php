<?php

declare(strict_types=1);

namespace CmsDocuments\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings, at /admin/ext/documents: whether document pages
 * get their details block automatically. Audited by the core as
 * settings.updated.
 */
final class SettingsPage
{
    private const array KEYS = ['auto_details'];

    public function handle(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $settings = $context->settings();
        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = $settings->get($key) !== false;
        }
        $errors = [];
        if ($request->getMethod() === 'POST') {
            foreach (self::KEYS as $key) {
                $values[$key] = $http->input($request, $key) === '1';
            }
            try {
                $settings->save($values);
                $http->flash($request, 'success', 'documents.saved');

                return $http->redirect($request, '/admin/ext/documents');
            } catch (ValidationException $e) {
                $errors = $e->errors;
            }
        }

        return $http->admin($request, '@documents/admin/settings.html.twig', [
            'page_title' => 'documents.settings.title',
            'values' => $values,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
