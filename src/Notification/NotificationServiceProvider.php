<?php

declare(strict_types=1);

namespace Cms\Notification;

use Cms\Contracts\Notification\NotifierInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\get;

final class NotificationServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            NotifierInterface::class => get(DatabaseNotifier::class),
        ];
    }
}
