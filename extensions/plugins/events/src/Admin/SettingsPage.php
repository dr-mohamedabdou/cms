<?php

declare(strict_types=1);

namespace CmsEvents\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The module's settings, at /admin/ext/events: whether event pages get
 * their details block automatically, and how many events the calendar
 * feed holds. Saving needs system.settings.manage, like core settings,
 * and is audited by the core as settings.updated.
 */
final class SettingsPage
{
    public const int MAX_FEED = 50;

    public function handle(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $settings = $context->settings();
        $values = ['auto_details' => $settings->get('auto_details') !== false, 'feed_limit' => (string) self::int($settings->get('feed_limit'), 50)];
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $values = ['auto_details' => $http->input($request, 'auto_details') === '1', 'feed_limit' => trim($http->input($request, 'feed_limit'))];
            if (preg_match('/^[1-9][0-9]?$/D', $values['feed_limit']) !== 1 || (int) $values['feed_limit'] > self::MAX_FEED) {
                $errors['feed_limit'] = 'events.error.feed_limit';
            }
            if ($errors === []) {
                try {
                    $settings->save(['auto_details' => $values['auto_details'], 'feed_limit' => (int) $values['feed_limit']]);
                    $http->flash($request, 'success', 'events.saved');

                    return $http->redirect($request, '/admin/ext/events');
                } catch (ValidationException $e) {
                    $errors = $e->errors;
                }
            }
        }
        $feed = $context->visitor()->url('/events/ical/upcoming');

        return $http->admin($request, '@events/admin/settings.html.twig', [
            'page_title' => 'events.settings.title',
            'values' => $values,
            'errors' => $errors,
            'feeds' => array_map(static fn(string $code): array => ['language' => $code, 'url' => $context->site()->url('/events/ical/upcoming') . '?language=' . $code], $context->site()->languages),
            'feed' => $feed,
        ], $errors === [] ? 200 : 422);
    }

    private static function int(mixed $value, int $default): int
    {
        return is_int($value) ? $value : $default;
    }
}
