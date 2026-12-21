<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailException;
use Cms\Contracts\Mail\MailMessage;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Extension\Api\PluginNotifier;
use Cms\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * A plugin's notifications (ADR-035). They are stored with the type
 * "plugin.{slug}.{key}" (hyphens in the slug become "_"), which the admin
 * translates as "{slug}.notification.{key}" (StoredNotification::messageKey()).
 *
 * @internal
 */
final readonly class PluginNotifierService implements PluginNotifier
{
    public const string PREFIX = 'plugin.';

    public function __construct(private string $slug, private Application $app) {}

    public function notify(string $userUuid, string $key, array $parameters = [], ?string $link = null, bool $email = false, string $level = self::INFO): bool
    {
        if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/D', $key) !== 1 || strlen($key) > 64) {
            throw new \InvalidArgumentException('Invalid notification key.');
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $userUuid) !== 1) {
            return false;
        }
        $user = $this->app->make(UserRepository::class)->findByUuid($userUuid);
        if ($user === null || $user->status !== UserStatus::Active) {
            return false;
        }
        $notification = new Notification(self::PREFIX . str_replace('-', '_', $this->slug) . '.' . $key, $level, $parameters, $link);
        $this->app->make(NotifierInterface::class)->notifyUser($user->uuid, $notification);
        if ($email) {
            $translator = $this->app->make(TranslatorInterface::class);
            $site = $this->app->make(SiteContext::class);
            $locale = $translator->supports($user->adminLocale) ? $user->adminLocale : $site->defaultLanguage;
            $message = $translator->translate($this->slug . '.notification.' . $key, $parameters, $locale);
            try {
                $this->app->make(MailerInterface::class)->send(new MailMessage(
                    $user->email,
                    mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 200),
                    $translator->translate('mail.notification.body', [
                        'name' => $user->displayName,
                        'message' => $message,
                        'url' => $link === null ? $site->url('/admin') : $site->url($link),
                        'site' => $site->name,
                    ], $locale),
                    $user->displayName,
                ));
            } catch (MailException | \InvalidArgumentException $e) {
                $this->app->make(LoggerInterface::class)->warning('Plugin {slug} could not e-mail a notification: {error}', ['slug' => $this->slug, 'error' => $e->getMessage(), 'user' => $user->uuid]);
            }
        }

        return true;
    }
}
