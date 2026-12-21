<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Foundation\Application;
use Cms\Settings\SettingsService;
use Psr\Log\LoggerInterface;

/**
 * The search backends this site has (ADR-034): the built-in database index
 * and those plugins add. A plugin backend that cannot be built is left out
 * and logged, so a broken plugin never breaks search.
 *
 * @internal
 */
final class BackendRegistry
{
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/D';

    /** @var array<string, SearchBackendInterface>|null */
    private ?array $backends = null;

    /**
     * @param list<\Closure(): SearchBackendInterface> $factories
     */
    public function __construct(
        private readonly DatabaseBackend $database,
        private readonly array $factories,
        private readonly SettingsService $settings,
        private readonly LoggerInterface $logger,
    ) {}

    public static function fromProviders(Application $app): self
    {
        $factories = [];
        foreach ($app->providersImplementing(SearchBackendProviderInterface::class) as $provider) {
            array_push($factories, ...$provider->searchBackends());
        }

        return new self($app->make(DatabaseBackend::class), $factories, $app->make(SettingsService::class), $app->make(LoggerInterface::class));
    }

    public function database(): DatabaseBackend
    {
        return $this->database;
    }

    /**
     * @return array<string, SearchBackendInterface> key => backend, the database index first
     */
    public function all(): array
    {
        if ($this->backends === null) {
            $backends = [DatabaseBackend::KEY => $this->database];
            foreach ($this->factories as $factory) {
                try {
                    $backend = $factory();
                    $key = $backend->key();
                    if (preg_match(self::KEY_PATTERN, $key) !== 1 || isset($backends[$key])) {
                        throw new \LogicException(sprintf('Invalid or repeated search backend key "%s".', $key));
                    }
                    $backends[$key] = $backend;
                } catch (\Throwable $e) {
                    $this->logger->error('A search backend was left out: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
                }
            }
            $this->backends = $backends;
        }

        return $this->backends;
    }

    /** The backend administrators chose, or the database index when it is gone. */
    public function selected(): SearchBackendInterface
    {
        $key = $this->settings->string(SearchSettings::NAMESPACE, 'backend');

        return $this->all()[$key] ?? $this->database;
    }

    /** True when visitors are served by a plugin's backend. */
    public function external(): ?SearchBackendInterface
    {
        $selected = $this->selected();

        return $selected === $this->database ? null : $selected;
    }
}
