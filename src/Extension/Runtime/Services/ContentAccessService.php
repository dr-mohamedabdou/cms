<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Api\Capability;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Api\ContentAccess;
use Cms\Foundation\Application;

/**
 * Content for plugins, in the REST API's representation and under the
 * acting user's permissions.
 *
 * @internal
 */
final readonly class ContentAccessService implements ContentAccess
{
    public function __construct(private string $slug, private bool $read, private bool $write, private Application $app) {}

    public function find(string $uuid): ?array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->find($uuid);
    }

    public function latest(string $type, string $language, int $limit = 10): array
    {
        $this->require($this->read, Capability::CONTENT_READ);

        return $this->gateway()->latest($type, $language, max(1, min($limit, 100)));
    }

    public function create(string $type, string $language, array $input): array
    {
        $this->require($this->write, Capability::CONTENT_WRITE);

        return $this->gateway()->create($type, $language, $input);
    }

    public function update(string $uuid, array $input): array
    {
        $this->require($this->write, Capability::CONTENT_WRITE);

        return $this->gateway()->update($uuid, $input);
    }

    private function gateway(): ContentGatewayInterface
    {
        return $this->app->make(ContentGatewayInterface::class);
    }

    private function require(bool $granted, string $capability): void
    {
        if (!$granted) {
            throw new CapabilityNotGrantedException($this->slug, $capability);
        }
    }
}
