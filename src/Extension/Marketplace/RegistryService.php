<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionPermissions;
use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;

/**
 * Brings each configured registry's index up to date (ADR-044): fetched
 * over HTTPS or read from the server for `extensions:refresh` and the daily
 * task, or uploaded by an administrator when the server cannot reach the
 * registry. An index is accepted only if it verifies with the registry's
 * pinned key, follows the format, is for that registry, and is not older
 * than the one already accepted (a lower serial, or the same serial with
 * other contents, is refused, so an old index cannot be replayed).
 *
 * @internal
 */
final readonly class RegistryService
{
    public const string FETCHED = 'fetch';
    public const string UPLOADED = 'upload';
    public const string FILE = 'file';
    /** An index may be built at most this far ahead of the site's clock. */
    private const int CLOCK_SKEW = 86400;

    public function __construct(
        private RegistryConfig $config,
        private RegistryRepository $repository,
        private RegistryCatalogue $catalogue,
        private RegistryTransport $transport,
        private Paths $paths,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * Refreshes one registry, or all of them. A registry that fails keeps
     * its last accepted index.
     *
     * @return array<string, ExtensionException|RegistryIndex> registry name => accepted index or the refusal
     *
     * @throws ExtensionException when the named registry is not configured
     */
    public function refresh(?string $name = null): array
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $sources = $this->config->sources();
        if ($name !== null) {
            $source = $sources[$name] ?? throw new ExtensionException('marketplace.error.unknown_registry', ['registry' => $name]);
            $sources = [$name => $source];
        }
        $results = [];
        foreach ($sources as $registry => $source) {
            try {
                [$json, $signature] = $this->read($source);
                $results[$registry] = $this->accept($source, $json, $signature, $source->isRemote() ? self::FETCHED : self::FILE);
            } catch (ExtensionException $e) {
                $results[$registry] = $e;
            }
        }

        return $results;
    }

    /**
     * Accepts an index and its signature that an administrator uploaded.
     *
     * @throws ExtensionException
     */
    public function import(string $name, string $json, string $signature): RegistryIndex
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $source = $this->config->source($name) ?? throw new ExtensionException('marketplace.error.unknown_registry', ['registry' => $name]);

        return $this->accept($source, $json, $signature, self::UPLOADED);
    }

    /**
     * Each configured registry with what is known of it, for the admin and
     * the console.
     *
     * @return list<array{name: string, location: string, remote: bool, fingerprint: string, serial: ?int, built_at: ?string, accepted_at: ?string, source: ?string, last_attempt_at: ?string, error: ?array{key: string, params: array<string, string>}, packages: int, vendors: int}>
     */
    public function status(): array
    {
        $list = [];
        foreach ($this->config->sources() as $name => $source) {
            $row = $this->repository->find($name);
            $index = $this->catalogue->index($name);
            $error = null;
            if ($row !== null && $row['last_error'] !== null) {
                $decoded = json_decode($row['last_error'], true);
                $error = ['key' => 'marketplace.error.refresh_failed', 'params' => []];
                if (is_array($decoded) && is_string($decoded['key'] ?? null)) {
                    $params = [];
                    foreach (is_array($decoded['params'] ?? null) ? $decoded['params'] : [] as $param => $value) {
                        if (is_string($param) && is_scalar($value)) {
                            $params[$param] = (string) $value;
                        }
                    }
                    $error = ['key' => $decoded['key'], 'params' => $params];
                }
            }
            $list[] = [
                'name' => $name,
                'location' => $source->location,
                'remote' => $source->isRemote(),
                'fingerprint' => $source->fingerprint(),
                'serial' => $index?->serial,
                'built_at' => $index?->builtAt->format('Y-m-d\TH:i:s\Z'),
                'accepted_at' => $index === null ? null : $row['accepted_at'] ?? null,
                'source' => $index === null ? null : $row['source'] ?? null,
                'last_attempt_at' => $row['last_attempt_at'] ?? null,
                'error' => $error,
                'packages' => $index === null ? 0 : count($index->packages),
                'vendors' => $index === null ? 0 : count($index->vendors),
            ];
        }

        return $list;
    }

    /**
     * @return array{0: string, 1: string} the index and its signature
     *
     * @throws ExtensionException
     */
    private function read(RegistrySource $source): array
    {
        if (!$source->isRemote()) {
            $json = self::file($source->location, IndexParser::MAX_BYTES);
            $signature = self::file($source->signatureLocation(), IndexSignature::MAX_BYTES);
            if ($json === null || $signature === null) {
                $this->failed($source, new ExtensionException('marketplace.error.fetch_failed', ['registry' => $source->name, 'reason' => 'the index or its signature cannot be read']));
            }

            return [$json, $signature];
        }
        $directory = $this->paths->storage('tmp');
        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }
        $index = $directory . '/registry-' . bin2hex(random_bytes(12));
        $signature = $index . '.sig';
        try {
            $this->transport->download($source->location, $index, IndexParser::MAX_BYTES);
            $this->transport->download($source->signatureLocation(), $signature, IndexSignature::MAX_BYTES);

            return [(string) file_get_contents($index), (string) file_get_contents($signature)];
        } catch (\RuntimeException $e) {
            $this->failed($source, new ExtensionException('marketplace.error.fetch_failed', ['registry' => $source->name, 'reason' => $e->getMessage()], $e));
        } finally {
            @unlink($index);
            @unlink($signature);
        }
    }

    /**
     * @throws ExtensionException
     */
    private function accept(RegistrySource $source, string $json, string $signature, string $kind): RegistryIndex
    {
        if (strlen($json) > IndexParser::MAX_BYTES) {
            $this->failed($source, new ExtensionException('marketplace.error.index_invalid', ['detail' => 'the index is larger than 8 MB']));
        }
        if (!IndexSignature::verify($source->name, $json, $signature, $source->publicKey)) {
            $this->failed($source, new ExtensionException('marketplace.error.index_signature', ['registry' => $source->name]));
        }
        try {
            $index = IndexParser::parse($json, $source->name);
        } catch (ExtensionException $e) {
            $this->failed($source, $e);
        }
        $now = $this->clock->now();
        if ($index->builtAt->getTimestamp() > $now->getTimestamp() + self::CLOCK_SKEW) {
            $this->failed($source, new ExtensionException('marketplace.error.index_future', ['registry' => $source->name]));
        }
        $stored = $this->repository->find($source->name);
        $hash = hash('sha256', $json);
        $previous = $stored === null ? null : $stored['serial'];
        if ($previous !== null && $index->serial < $previous) {
            $this->failed($source, new ExtensionException('marketplace.error.index_rollback', ['registry' => $source->name, 'serial' => (string) $index->serial, 'accepted' => (string) $previous]));
        }
        if ($previous !== null && $index->serial === $previous && $stored['index_sha256'] !== $hash) {
            $this->failed($source, new ExtensionException('marketplace.error.index_serial_reused', ['registry' => $source->name, 'serial' => (string) $index->serial]));
        }

        if ($previous === $index->serial) {
            $this->repository->attempt($source->name, $now, null);
        } else {
            $this->repository->accept($source->name, $index, $json, $signature, $kind, $now);
            $this->audit->record('extension.registry.accepted', 'extension_registry', $source->name, [
                'serial' => $index->serial,
                'previous_serial' => $previous,
                'built_at' => $index->builtAt->format('Y-m-d\TH:i:s\Z'),
                'source' => $kind,
                'sha256' => $hash,
                'packages' => count($index->packages),
            ]);
        }
        $this->catalogue->forget();

        return $index;
    }

    /**
     * Records a refusal against the registry and throws it.
     *
     * @throws ExtensionException
     */
    private function failed(RegistrySource $source, ExtensionException $e): never
    {
        $this->repository->attempt($source->name, $this->clock->now(), json_encode(['key' => $e->key, 'params' => $e->params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->audit->record('extension.registry.refused', 'extension_registry', $source->name, ['reason' => $e->key] + $e->params);

        throw $e;
    }

    private static function file(string $path, int $max): ?string
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size === false || $size > $max) {
            return null;
        }
        $content = file_get_contents($path);

        return is_string($content) ? $content : null;
    }
}
