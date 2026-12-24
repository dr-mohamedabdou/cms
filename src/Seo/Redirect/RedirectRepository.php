<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Cms\Database\Connection;
use Cms\Database\Query\QueryBuilder;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * The redirects table (DATABASE_SCHEMA.md §5.7).
 *
 * @internal
 */
final readonly class RedirectRepository
{
    private const array COLUMNS = ['id', 'uuid', 'source_path', 'target', 'status_code', 'hits', 'last_hit_at', 'created_at', 'updated_at'];

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function findBySource(string $source): ?Redirect
    {
        $row = $this->db->table('redirects')->select(...self::COLUMNS)->where('source_hash', self::hash($source))->first();
        if ($row === null || Row::string($row, 'source_path') !== $source) {
            return null;
        }

        return Redirect::fromRow($row);
    }

    public function findByUuid(string $uuid): ?Redirect
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('redirects')->select(...self::COLUMNS)->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : Redirect::fromRow($row);
    }

    public function count(string $search = ''): int
    {
        return $this->filtered($search)->count();
    }

    /**
     * @return list<Redirect> newest first
     */
    public function search(string $search, int $limit, int $offset): array
    {
        $rows = $this->filtered($search)->select(...self::COLUMNS)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit($limit)->offset($offset)->get();

        return array_map(Redirect::fromRow(...), $rows);
    }

    /**
     * @return list<Redirect> oldest first, for exports
     */
    public function page(int $limit, int $offset): array
    {
        $rows = $this->db->table('redirects')->select(...self::COLUMNS)->orderBy('id')->limit($limit)->offset($offset)->get();

        return array_map(Redirect::fromRow(...), $rows);
    }

    /**
     * @param array{source: string, target: ?string, status: int} $values
     */
    public function insert(string $uuidBytes, array $values, ?int $userId): int
    {
        $now = $this->clock->now();

        return (int) $this->db->table('redirects')->insertGetId([
            'uuid' => $uuidBytes,
            'source_path' => $values['source'],
            'source_hash' => self::hash($values['source']),
            'target' => $values['target'],
            'status_code' => $values['status'],
            'hits' => 0,
            'created_by' => $userId,
            'updated_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array{source: string, target: ?string, status: int} $values
     */
    public function update(int $id, array $values, ?int $userId): void
    {
        $this->db->table('redirects')->where('id', $id)->update([
            'source_path' => $values['source'],
            'source_hash' => self::hash($values['source']),
            'target' => $values['target'],
            'status_code' => $values['status'],
            'updated_by' => $userId,
            'updated_at' => $this->clock->now(),
        ]);
    }

    public function delete(int $id): void
    {
        $this->db->table('redirects')->where('id', $id)->delete();
    }

    public function recordHit(int $id): void
    {
        $this->db->statement(
            'UPDATE ' . $this->db->quoteTable('redirects') . ' SET `hits` = `hits` + 1, `last_hit_at` = ? WHERE `id` = ?',
            [$this->clock->now(), $id],
        );
    }

    public static function hash(string $source): string
    {
        return hash('sha256', $source);
    }

    private function filtered(string $search): QueryBuilder
    {
        $query = $this->db->table('redirects');
        if ($search !== '') {
            $like = '%' . addcslashes(mb_substr($search, 0, 200), '%_\\') . '%';
            $query->where(static function (QueryBuilder $q) use ($like): void {
                $q->where('source_path', 'LIKE', $like)->orWhere('target', 'LIKE', $like);
            });
        }

        return $query;
    }
}
