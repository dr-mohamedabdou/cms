<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Extension\Api\RedirectAccess;
use Cms\Foundation\Application;
use Cms\Seo\Redirect\Redirect;
use Cms\Seo\Redirect\RedirectService;

/**
 * Redirects for plugins, through the core RedirectService: its permission
 * check, validation, loop protection and audit entry apply unchanged.
 *
 * @internal
 */
final readonly class RedirectAccessService implements RedirectAccess
{
    public function __construct(private Application $app) {}

    public function list(int $offset = 0, int $limit = 100): array
    {
        $page = $this->service()->page(max(0, $offset), min(self::MAX_LIMIT, max(1, $limit)));

        return ['total' => $page['total'], 'items' => array_map(self::view(...), $page['items'])];
    }

    public function exists(string $source): bool
    {
        return $this->service()->sourceExists($source);
    }

    public function create(string $source, ?string $target, int $status): array
    {
        return self::view($this->service()->create(['source' => $source, 'target' => $target ?? '', 'status' => (string) $status]));
    }

    public function createMany(array $rows): array
    {
        $input = array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['target'] ?? '', 'status' => (string) $row['status']], $rows);

        return array_map(self::view(...), $this->service()->createMany($input));
    }

    private function service(): RedirectService
    {
        return $this->app->make(RedirectService::class);
    }

    /**
     * @return array{uuid: string, source: string, target: ?string, status: int, hits: int}
     */
    private static function view(Redirect $redirect): array
    {
        return ['uuid' => $redirect->uuid, 'source' => $redirect->source, 'target' => $redirect->target, 'status' => $redirect->status, 'hits' => $redirect->hits];
    }
}
