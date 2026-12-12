<?php

declare(strict_types=1);

namespace Cms\Foundation;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Cms\Foundation\Config\ConfigLoader;
use Cms\Foundation\Container\BootableProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Foundation\Container\SignedProviderInterface;
use DI\Container;
use DI\ContainerBuilder;
use Psr\Container\ContainerInterface;

/**
 * Composition root of one installation.
 *
 * Holds paths, configuration, the service providers and the PSR-11 container.
 * Entry points (public/index.php, bin/cms) obtain kernels from the container.
 * There is no static access to the application: services receive what they need
 * through constructor injection (ADR-004).
 */
final class Application
{
    private ?Container $container = null;

    private bool $booted = false;

    /**
     * @param list<ServiceProviderInterface> $providers
     */
    private function __construct(
        public readonly Paths $paths,
        public readonly Config $config,
        private readonly array $providers,
    ) {}

    /**
     * Use Cms\Bootstrap\AppFactory, which supplies the core provider list.
     *
     * @param list<class-string> $coreProviders
     * @param array<string, mixed> $configOverrides
     * @param (callable(Paths, Config): list<ServiceProviderInterface>)|null $extensionProviders
     *        providers built at runtime (the plugin engine's), appended after the others
     */
    public static function create(Paths $paths, array $coreProviders, array $configOverrides = [], ?callable $extensionProviders = null): self
    {
        $config = ConfigLoader::load($paths, $configOverrides);

        date_default_timezone_set('UTC');
        mb_internal_encoding('UTF-8');

        $providers = [];
        foreach ([...$coreProviders, ...$config->stringList('app.providers')] as $class) {
            if (!class_exists($class) || !is_subclass_of($class, ServiceProviderInterface::class)) {
                throw new ConfigException(sprintf('"%s" is not a service provider.', $class));
            }
            $providers[] = new $class();
        }
        if ($extensionProviders !== null) {
            foreach ($extensionProviders($paths, $config) as $provider) {
                $providers[] = $provider;
            }
        }

        return new self($paths, $config, $providers);
    }

    public function environment(): Environment
    {
        return Environment::fromConfig($this->config->string('app.env', 'production'));
    }

    public function isDebug(): bool
    {
        return $this->config->bool('app.debug');
    }

    /**
     * Installation state. Phase 3 extends this with the system_identity check (SECURITY.md §2).
     */
    public function isInstalled(): bool
    {
        return is_file($this->paths->storage('installed.lock'));
    }

    /**
     * @return list<ServiceProviderInterface>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * @template T of object
     *
     * @param list<class-string<T>>|class-string<T> $capability
     *
     * @return list<T>
     */
    public function providersImplementing(string|array $capability): array
    {
        $capability = (array) $capability;
        $result = [];
        foreach ($this->providers as $provider) {
            foreach ($capability as $interface) {
                if ($provider instanceof $interface) {
                    $result[] = $provider;
                    break;
                }
            }
        }

        /** @var list<T> $result */
        return $result;
    }

    /**
     * Runs the bootable providers once (plugins' boot()). Called by the HTTP and
     * console kernels before they handle anything.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;
        foreach ($this->providersImplementing(BootableProviderInterface::class) as $provider) {
            $provider->boot($this);
        }
    }

    public function container(): ContainerInterface
    {
        return $this->container ??= $this->buildContainer();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    public function make(string $id): object
    {
        $service = $this->container()->get($id);
        if (!$service instanceof $id) {
            throw new \LogicException(sprintf('Container entry "%s" has an unexpected type.', $id));
        }

        return $service;
    }

    /**
     * Converts PHP warnings/notices into exceptions and logs fatal errors.
     * Called by entry points only (not by tests, which have their own handlers).
     */
    public function registerErrorHandlers(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', $this->isDebug() && !$this->environment()->isProduction() ? '1' : '0');
        ini_set('log_errors', '1');

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
    }

    private function buildContainer(): Container
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        $builder->useAttributes(false);

        if ($this->config->bool('app.compile_container', $this->environment()->isProduction())) {
            $builder->enableCompilation($this->paths->cache('container'), $this->compiledContainerClass());
        }

        foreach ($this->providers as $provider) {
            $builder->addDefinitions($provider->definitions());
        }

        $container = $builder->build();
        // Runtime values cannot be compiled; they are injected after build.
        $container->set(self::class, $this);
        $container->set(Paths::class, $this->paths);
        $container->set(Config::class, $this->config);

        return $container;
    }

    /**
     * The compiled class name changes whenever the provider set or core version
     * changes, so a stale compiled container is never reused.
     */
    private function compiledContainerClass(): string
    {
        $signature = Version::CORE . '|' . implode('|', array_map(
            static fn(object $p): string => $p::class . ($p instanceof SignedProviderInterface ? '#' . $p->signature() : ''),
            $this->providers,
        ));

        return 'CmsContainer_' . substr(hash('sha256', $signature), 0, 16);
    }
}
