<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Events;

use Cms\Events\EventDispatcher;
use Cms\Events\FilterRegistry;
use Cms\Events\ListenerProvider;
use Cms\Events\NamedEventInterface;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\StoppableEventInterface;

#[CoversClass(EventDispatcher::class)]
#[CoversClass(ListenerProvider::class)]
#[CoversClass(FilterRegistry::class)]
final class EventsTest extends TestCase
{
    public function testListenersRunByPriorityThenRegistrationOrderAndMatchByNameAndType(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        $event = new TestPublishedEvent();

        $provider->listen(TestPublishedEvent::class, static function (TestPublishedEvent $e): void {
            $e->log[] = 'class-0';
        });
        $provider->listen('content.item.published', static function (TestPublishedEvent $e): void {
            $e->log[] = 'name-10';
        }, 10);
        $provider->listen(NamedEventInterface::class, static function (TestPublishedEvent $e): void {
            $e->log[] = 'interface-0';
        });
        $provider->listen('other.event', static function (TestPublishedEvent $e): void {
            $e->log[] = 'never';
        });

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame(['name-10', 'class-0', 'interface-0'], $event->log);
    }

    public function testStoppableEventsStopPropagation(): void
    {
        $provider = new ListenerProvider();
        $event = new TestPublishedEvent();
        $provider->listen(TestPublishedEvent::class, static function (TestPublishedEvent $e): void {
            $e->log[] = 'first';
            $e->stopped = true;
        });
        $provider->listen(TestPublishedEvent::class, static function (TestPublishedEvent $e): void {
            $e->log[] = 'second';
        });

        (new EventDispatcher($provider))->dispatch($event);

        self::assertSame(['first'], $event->log);
    }

    public function testLazyListenersAreResolvedFromTheContainer(): void
    {
        $app = TestApplication::create();
        $app->make(ListenerProvider::class)->listen(TestPublishedEvent::class, [TestListener::class, 'handle']);
        $event = new TestPublishedEvent();

        $app->make(EventDispatcherInterface::class)->dispatch($event);

        self::assertSame(['lazy'], $event->log);
    }

    public function testFiltersTransformValuesInPriorityOrder(): void
    {
        $filters = new FilterRegistry();
        $filters->add('seo.title', static fn(string $v, string $sep): string => $v . $sep . 'Site');
        $filters->add('seo.title', static fn(string $v): string => strtoupper($v), 5);

        self::assertSame('HOME | Site', $filters->apply('seo.title', 'home', ' | '));
        self::assertSame('untouched', $filters->apply('missing', 'untouched'));
        self::assertTrue($filters->has('seo.title'));

        $this->expectException(\InvalidArgumentException::class);
        $filters->add('Bad Name', static fn(mixed $v): mixed => $v);
    }
}

final class TestPublishedEvent implements NamedEventInterface, StoppableEventInterface
{
    /** @var list<string> */
    public array $log = [];

    public bool $stopped = false;

    public function eventName(): string
    {
        return 'content.item.published';
    }

    public function isPropagationStopped(): bool
    {
        return $this->stopped;
    }
}

final class TestListener
{
    public function handle(TestPublishedEvent $event): void
    {
        $event->log[] = 'lazy';
    }
}
