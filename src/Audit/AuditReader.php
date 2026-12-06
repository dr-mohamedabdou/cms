<?php

declare(strict_types=1);

namespace Cms\Audit;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Database\Query\QueryBuilder;

/**
 * Reads the audit log for the admin viewer. Requires "audit.read".
 */
final readonly class AuditReader
{
    public const string PERMISSION = 'audit.read';

    public function __construct(private Connection $db, private AuthorizerInterface $authorizer) {}

    /**
     * Newest first. $action matches a whole action or a dotted prefix ("auth" matches "auth.login.failed").
     *
     * @return array{entries: list<AuditEntry>, total: int}
     */
    public function page(string $action, string $actor, int $limit, int $offset): array
    {
        $this->authorizer->authorize(self::PERMISSION);
        $query = fn(): QueryBuilder => $this->filtered($action, $actor);
        $total = $query()->count();
        $rows = $query()->orderBy('id', 'desc')->limit($limit)->offset($offset)->get();

        return ['entries' => array_map(AuditEntry::fromRow(...), $rows), 'total' => $total];
    }

    private function filtered(string $action, string $actor): QueryBuilder
    {
        $query = $this->db->table(AuditLogger::TABLE);
        if ($action !== '') {
            $escaped = addcslashes($action, '%_\\');
            $query->where(static fn(QueryBuilder $q): QueryBuilder => $q->where('action', $action)->orWhere('action', 'LIKE', $escaped . '.%'));
        }
        if ($actor !== '') {
            $query->where('actor_label', 'LIKE', '%' . addcslashes($actor, '%_\\') . '%');
        }

        return $query;
    }
}
