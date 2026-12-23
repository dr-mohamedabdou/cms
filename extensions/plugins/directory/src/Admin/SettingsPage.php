<?php

declare(strict_types=1);

namespace CmsDirectory\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings, at /admin/ext/directory: which contact details of
 * people the site shows (on pages, in lists, vCards, structured data and
 * the public content API), and whether profile and department pages get
 * their details block automatically. Audited by the core as
 * settings.updated.
 */
final class SettingsPage
{
    private const array KEYS = ['show_email', 'show_phone', 'auto_details'];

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
                $http->flash($request, 'success', 'directory.saved');

                return $http->redirect($request, '/admin/ext/directory');
            } catch (ValidationException $e) {
                $errors = $e->errors;
            }
        }

        return $http->admin($request, '@directory/admin/settings.html.twig', [
            'page_title' => 'directory.settings.title',
            'values' => $values,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }
}
