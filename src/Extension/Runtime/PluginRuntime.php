<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Events\FilterRegistry;
use Cms\Extension\Api\Event\PluginEvent;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Foundation\Application;
use Cms\Scheduler\TaskRun;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs plugin code with failure isolation (ADR-029):
 *  - an exception in register() or boot() marks the plugin failed, removes it
 *    from the state file and notifies Super Administrators;
 *  - an exception in a listener, filter or hook is logged with the plugin's
 *    slug and skipped, so the core action goes on.
 *
 * @internal
 */
final class PluginRuntime
{
    /** @var array<string, PluginContextImpl> */
    private array $contexts = [];

    /** @var array<string, object> */
    private array $handlers = [];

    private ?PluginServiceProvider $provider = null;

    /** @var array<string, int> */
    private array $errors = [];

    public function __construct(
        private readonly Application $app,
        private readonly StateFile $state,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
        private readonly FilterRegistry $filters,
    ) {}

    public function boot(PluginServiceProvider $provider): void
    {
        $this->provider = $provider;
        foreach ($provider->failures() as $slug => $error) {
            if (!$error instanceof UpgradePendingException) {
                $this->fail($slug, $error);
            }
        }
        foreach ($provider->plugins() as $slug => $plugin) {
            try {
                $plugin->instance->boot($this->context($slug));
            } catch (\Throwable $e) {
                $provider->disable($slug, $e);
                $this->fail($slug, $e);
                continue;
            }
            foreach ($plugin->registration->filters as $name => $entries) {
                foreach ($entries as $entry) {
                    $handler = $entry['handler'];
                    $this->filters->add($name, fn(mixed $value, mixed ...$args): mixed => $this->filter($slug, $handler, $value, array_values($args)), $entry['priority']);
                }
            }
        }
    }

    public function provider(): ?PluginServiceProvider
    {
        return $this->provider;
    }

    public function context(string $slug): PluginContextImpl
    {
        $plugin = $this->provider?->plugin($slug) ?? throw new \LogicException(sprintf('The plugin "%s" is not loaded.', $slug));

        return $this->contexts[$slug] ??= new PluginContextImpl($plugin, $this->app);
    }

    /**
     * Delivers a public event to the listeners of every active plugin.
     *
     * @param array<string, mixed> $payload
     */
    public function dispatch(string $name, array $payload): void
    {
        if ($this->provider === null) {
            return;
        }
        $event = new PluginEvent($name, $payload);
        foreach ($this->provider->plugins() as $slug => $plugin) {
            foreach ($plugin->registration->listeners[$name] ?? [] as $handler) {
                $this->isolated($slug, $handler, fn(object $instance, string $method): mixed => $instance->{$method}($event, $this->context($slug)), null);
            }
        }
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function renderHook(PluginServiceProvider $provider, string $name, array $vars): string
    {
        $html = '';
        foreach ($provider->plugins() as $slug => $plugin) {
            foreach ($plugin->registration->hooks[$name] ?? [] as $handler) {
                $output = $this->isolated($slug, $handler, fn(object $instance, string $method): mixed => $instance->{$method}($vars, $this->context($slug)), '');
                $html .= is_string($output) ? $output : '';
            }
        }

        return $html;
    }

    /**
     * Calls a plugin's Twig function. Errors are logged and give an empty result.
     *
     * @param array{0: class-string, 1: string} $handler
     * @param list<mixed> $arguments
     */
    public function twigFunction(string $slug, array $handler, array $arguments): mixed
    {
        return $this->isolated($slug, $handler, fn(object $instance, string $method): mixed => $instance->{$method}($this->context($slug), ...$arguments), '');
    }

    /**
     * Runs a plugin's scheduled task (called by the scheduler through
     * PluginServiceProvider). Unlike hooks, a failure is not swallowed: the
     * scheduler records it against the task.
     */
    public function runTask(TaskRun $run, string $slug, string $task): ?string
    {
        $plugin = $this->provider?->plugin($slug);
        $definition = $plugin?->registration->tasks[$task] ?? null;
        if ($definition === null) {
            return 'skipped: the plugin is not active';
        }
        $handler = $definition['handler'];
        $instance = $this->handler($handler);
        if (!method_exists($instance, $handler[1])) {
            throw new \LogicException(sprintf('"%s::%s" does not exist.', $handler[0], $handler[1]));
        }
        try {
            $result = $instance->{$handler[1]}($this->context($slug));
        } catch (\Throwable $e) {
            $this->errors[$slug] = ($this->errors[$slug] ?? 0) + 1;

            throw $e;
        }

        return is_string($result) ? mb_substr($result, 0, 255) : null;
    }

    /**
     * A plugin's search backend: built with no arguments, or with the
     * plugin's context when that is the constructor's only required one.
     *
     * @param class-string<\Cms\Contracts\Search\SearchBackendInterface> $class
     */
    public function searchBackend(string $slug, string $class): \Cms\Contracts\Search\SearchBackendInterface
    {
        return $this->contextual($slug, $class, 'search backend');
    }

    /**
     * A plugin's transition guard, built like a search backend.
     *
     * @param class-string<\Cms\Contracts\Workflow\TransitionGuardInterface> $class
     */
    public function transitionGuard(string $slug, string $class): \Cms\Contracts\Workflow\TransitionGuardInterface
    {
        return $this->contextual($slug, $class, 'transition guard');
    }

    /**
     * A plugin's report, built like a search backend.
     *
     * @param class-string<\Cms\Contracts\Report\ReportInterface> $class
     */
    public function report(string $slug, string $class): \Cms\Contracts\Report\ReportInterface
    {
        return $this->contextual($slug, $class, 'report');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function contextual(string $slug, string $class, string $what): object
    {
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        $required = $constructor?->getNumberOfRequiredParameters() ?? 0;
        $first = $constructor?->getParameters()[0] ?? null;
        $type = $first?->getType();
        if ($required === 0) {
            return $reflection->newInstance();
        }
        if ($required === 1 && $type instanceof \ReflectionNamedType && $type->getName() === \Cms\Extension\Api\PluginContext::class) {
            return $reflection->newInstance($this->context($slug));
        }

        throw new \LogicException(sprintf('The %s "%s" needs a constructor without arguments or with only the PluginContext.', $what, $class));
    }

    /**
     * The handler object of a route, listener, filter or hook.
     *
     * @param array{0: class-string, 1: string} $handler
     */
    public function handler(array $handler): object
    {
        [$class] = $handler;
        if (!isset($this->handlers[$class])) {
            $reflection = new \ReflectionClass($class);
            $constructor = $reflection->getConstructor();
            if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
                throw new \LogicException(sprintf('The handler class "%s" needs a constructor without arguments.', $class));
            }
            $this->handlers[$class] = $reflection->newInstance();
        }

        return $this->handlers[$class];
    }

    /** Errors caught from a plugin's listeners, filters, hooks and Twig functions in this request. */
    public function errorCount(string $slug): int
    {
        return $this->errors[$slug] ?? 0;
    }

    /**
     * Marks a plugin failed: recorded, removed from the state file and reported.
     */
    public function fail(string $slug, \Throwable $error): void
    {
        $this->logger->error('Plugin {plugin} failed and was disabled: {message}', ['plugin' => $slug, 'message' => $error->getMessage(), 'exception' => $error]);
        try {
            $states = $this->state->all();
            unset($states[$slug]);
            $this->state->write($states);
            $repository = $this->app->make(ExtensionRepository::class);
            $record = $repository->find('plugin', $slug);
            if ($record !== null && $record->status !== ExtensionRecord::FAILED) {
                $repository->update($record->id, [
                    'status' => ExtensionRecord::FAILED,
                    'last_error' => mb_substr($error::class . ': ' . $error->getMessage(), 0, 2000),
                    'failed_at' => $this->clock->now(),
                    'updated_at' => $this->clock->now(),
                ]);
                $this->app->make(NotifierInterface::class)->notifyPermission(
                    ExtensionPermissions::MANAGE,
                    new Notification('extensions.plugin_failed', Notification::DANGER, ['plugin' => $slug], '/admin/extensions'),
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('The failure of plugin {plugin} could not be recorded: {message}', ['plugin' => $slug, 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param list<mixed> $args
     */
    private function filter(string $slug, array $handler, mixed $value, array $args): mixed
    {
        return $this->isolated($slug, $handler, fn(object $instance, string $method): mixed => $instance->{$method}($value, $this->context($slug), ...$args), $value);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param callable(object, string): mixed $call
     */
    private function isolated(string $slug, array $handler, callable $call, mixed $fallback): mixed
    {
        try {
            $instance = $this->handler($handler);
            if (!method_exists($instance, $handler[1])) {
                throw new \LogicException(sprintf('"%s::%s" does not exist.', $handler[0], $handler[1]));
            }

            return $call($instance, $handler[1]);
        } catch (\Throwable $e) {
            $this->errors[$slug] = ($this->errors[$slug] ?? 0) + 1;
            $this->logger->error('Plugin {plugin} handler {handler} failed: {message}', [
                'plugin' => $slug,
                'handler' => $handler[0] . '::' . $handler[1],
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            return $fallback;
        }
    }
}
