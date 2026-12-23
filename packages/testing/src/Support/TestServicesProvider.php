<?php

declare(strict_types=1);

namespace Cms\Testing\Support;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Container\ServiceProviderInterface;
use Psr\Clock\ClockInterface;

use function DI\create;
use function DI\get;

/**
 * Test doubles for authentication tests: a clock the test can move and a
 * mailer that keeps messages in memory.
 *
 * @internal the core's own test support; a plugin's tests use PluginTestCase
 */
final class TestServicesProvider implements ServiceProviderInterface
{
    public const string START = '2026-12-07 09:00:00';

    public function definitions(): array
    {
        return [
            FrozenClock::class => create()->constructor(self::START),
            ClockInterface::class => get(FrozenClock::class),
            ArrayMailer::class => create(),
            MailerInterface::class => get(ArrayMailer::class),
        ];
    }
}
