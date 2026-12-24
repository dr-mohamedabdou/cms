<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Extension\ExtensionException;

/**
 * The accepted index of every configured registry, checked again against
 * the pinned key each time it is read (so changing a registry's key in the
 * configuration stops trusting what the old key signed). Kept for the
 * request.
 *
 * @internal
 */
final class RegistryCatalogue
{
    /** @var array<string, RegistryIndex>|null */
    private ?array $indexes = null;

    public function __construct(private readonly RegistryConfig $config, private readonly RegistryRepository $repository) {}

    /**
     * @return array<string, RegistryIndex> registry name => index, in configured order
     */
    public function indexes(): array
    {
        if ($this->indexes !== null) {
            return $this->indexes;
        }
        $indexes = [];
        foreach ($this->config->sources() as $name => $source) {
            $index = $this->load($source);
            if ($index !== null) {
                $indexes[$name] = $index;
            }
        }

        return $this->indexes = $indexes;
    }

    public function index(string $name): ?RegistryIndex
    {
        return $this->indexes()[$name] ?? null;
    }

    /**
     * The first registry that lists a package.
     *
     * @return array{registry: string, package: RegistryPackage}|null
     */
    public function find(string $type, string $slug): ?array
    {
        foreach ($this->indexes() as $name => $index) {
            $package = $index->package($type, $slug);
            if ($package !== null) {
                return ['registry' => $name, 'package' => $package];
            }
        }

        return null;
    }

    /**
     * Vendor keys the registries vouch for, revoked ones included (the first
     * registry wins when two list the same key id). Check each with revocation().
     *
     * @return array<string, string> key id => raw public key
     */
    public function vendorKeys(): array
    {
        $keys = [];
        foreach ($this->indexes() as $index) {
            foreach ($index->vendors as $keyId => $vendor) {
                $keys[$keyId] ??= $vendor->publicKey;
            }
        }

        return $keys;
    }

    /**
     * Why a registry revoked this key, or null. A revocation names the key
     * id and its public key: a key that only shares the id is not affected.
     */
    public function revocation(string $keyId, string $publicKey): ?string
    {
        foreach ($this->indexes() as $index) {
            $vendor = $index->vendors[$keyId] ?? null;
            if ($vendor !== null && $vendor->revoked && hash_equals($vendor->publicKey, $publicKey)) {
                return $vendor->revokedReason ?? '';
            }
        }

        return null;
    }

    public function forget(): void
    {
        $this->indexes = null;
    }

    private function load(RegistrySource $source): ?RegistryIndex
    {
        try {
            $row = $this->repository->find($source->name);
        } catch (\Throwable) {
            // Before the migration (or without a database) there is no index yet.
            return null;
        }
        if ($row === null || $row['index_json'] === null || $row['signature'] === null) {
            return null;
        }
        if (!IndexSignature::verify($source->name, $row['index_json'], $row['signature'], $source->publicKey)) {
            return null;
        }
        try {
            return IndexParser::parse($row['index_json'], $source->name);
        } catch (ExtensionException) {
            return null;
        }
    }
}
