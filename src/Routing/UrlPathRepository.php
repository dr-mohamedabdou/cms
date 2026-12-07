<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * The url_paths table (DATABASE_SCHEMA.md §5.7, ADR-027). Paths are stored
 * decoded and without the language prefix. Each subject has at most one
 * canonical path; its earlier paths stay as non-canonical rows that redirect.
 *
 * @internal
 */
final readonly class UrlPathRepository
{
    public const string CONTENT = 'content';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * @return array{subject_type: string, subject_id: int, canonical: bool}|null
     */
    public function find(string $language, string $path): ?array
    {
        $row = $this->db->table('url_paths')
            ->select('subject_type', 'subject_id', 'is_canonical', 'path')
            ->where('language_code', $language)
            ->where('path_hash', self::hash($path))
            ->first();
        if ($row === null || Row::string($row, 'path') !== $path) {
            return null;
        }

        return ['subject_type' => Row::string($row, 'subject_type'), 'subject_id' => Row::int($row, 'subject_id'), 'canonical' => Row::bool($row, 'is_canonical')];
    }

    public function canonical(string $type, int $id): ?string
    {
        return $this->canonicalMany($type, [$id])[$id] ?? null;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string> subject id => canonical path
     */
    public function canonicalMany(string $type, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $paths = [];
        foreach ($this->db->table('url_paths')->select('subject_id', 'path')->where('subject_type', $type)->whereIn('subject_id', array_values(array_unique($ids)))->where('is_canonical', true)->get() as $row) {
            $paths[Row::int($row, 'subject_id')] = Row::string($row, 'path');
        }

        return $paths;
    }

    /**
     * Makes $path the subject's canonical path. Its previous canonical path
     * becomes a redirect; a redirect that another subject left at $path is
     * taken over.
     *
     * @return bool whether the canonical path changed
     *
     * @throws PathTakenException when another subject's canonical path is $path
     */
    public function setCanonical(string $type, int $id, string $language, string $path): bool
    {
        $hash = self::hash($path);
        $existing = $this->db->table('url_paths')->select('id', 'subject_type', 'subject_id', 'is_canonical')
            ->where('language_code', $language)->where('path_hash', $hash)->lockForUpdate()->first();
        $own = $existing !== null && Row::string($existing, 'subject_type') === $type && Row::int($existing, 'subject_id') === $id;
        if ($own && Row::bool($existing, 'is_canonical')) {
            return false;
        }
        if ($existing !== null && !$own) {
            if (Row::bool($existing, 'is_canonical')) {
                throw new PathTakenException(Row::string($existing, 'subject_type'), Row::int($existing, 'subject_id'));
            }
            $this->db->table('url_paths')->where('id', Row::int($existing, 'id'))->delete();
        }
        $this->db->table('url_paths')->where('subject_type', $type)->where('subject_id', $id)->where('is_canonical', true)
            ->update(['is_canonical' => false]);
        if ($own) {
            $this->db->table('url_paths')->where('id', Row::int($existing, 'id'))->update(['is_canonical' => true]);
        } else {
            $this->db->table('url_paths')->insert([
                'language_code' => $language,
                'path' => $path,
                'path_hash' => $hash,
                'subject_type' => $type,
                'subject_id' => $id,
                'is_canonical' => true,
                'created_at' => $this->clock->now(),
            ]);
        }

        return true;
    }

    public function forget(string $type, int $id): void
    {
        $this->db->table('url_paths')->where('subject_type', $type)->where('subject_id', $id)->delete();
    }

    public static function hash(string $path): string
    {
        return hash('sha256', $path);
    }
}
