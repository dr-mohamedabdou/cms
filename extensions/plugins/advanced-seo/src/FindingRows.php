<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Contracts\Report\ReportRows;
use Cms\Extension\Api\Database\Query;
use Cms\Extension\Api\PluginContext;

/**
 * The findings of one severity for the report (ADR-041), read a page at a
 * time from the findings table, ordered by finding and page title.
 */
final readonly class FindingRows implements ReportRows
{
    private const int CHUNK = 500;

    /**
     * @param array<string, string> $typeNames type key => name in the viewer's language
     */
    public function __construct(
        private PluginContext $context,
        private string $severity,
        private ?string $type,
        private ?string $language,
        private array $typeNames,
    ) {}

    public function count(): int
    {
        return $this->query()->count();
    }

    public function slice(int $offset, int $limit): array
    {
        $rows = $this->query()->orderBy('kind')->orderBy('title')->orderBy('id')->limit(max(1, $limit))->offset(max(0, $offset))->get();

        return array_values(array_map($this->row(...), $rows));
    }

    public function all(): iterable
    {
        $offset = 0;
        do {
            $rows = $this->slice($offset, self::CHUNK);
            yield from $rows;
            $offset += self::CHUNK;
        } while (count($rows) === self::CHUNK);
    }

    private function query(): Query
    {
        $query = $this->context->database()->table('findings')->where('severity', $this->severity);
        if ($this->language !== null) {
            $query->where('language', $this->language);
        }
        if ($this->type !== null) {
            $query->where('type', $this->type);
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private function row(array $row): array
    {
        $text = static fn(string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';

        return [
            'title' => $text('title'),
            'path' => $text('path'),
            'language' => $text('language'),
            'type_name' => $this->typeNames[$text('type')] ?? $text('type'),
            'kind' => $text('kind'),
            'detail' => $text('detail'),
            'type' => $text('type'),
            'uuid' => $text('item'),
        ];
    }
}
