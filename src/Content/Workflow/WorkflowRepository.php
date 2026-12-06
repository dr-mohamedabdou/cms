<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Database\Connection;

/**
 * Storage for workflows, cached for the process.
 *
 * @internal
 */
final class WorkflowRepository
{
    /** @var array<int, Workflow>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array<int, Workflow> id => workflow
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->table('workflows')->orderBy('id')->get() as $row) {
                $workflow = Workflow::fromRow($row);
                $this->cache[$workflow->id] = $workflow;
            }
        }

        return $this->cache;
    }

    public function find(int $id): ?Workflow
    {
        return $this->all()[$id] ?? null;
    }

    public function findByKey(string $key): ?Workflow
    {
        foreach ($this->all() as $workflow) {
            if ($workflow->key === $key) {
                return $workflow;
            }
        }

        return null;
    }
}
