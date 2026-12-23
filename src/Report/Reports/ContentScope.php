<?php

declare(strict_types=1);

namespace Cms\Report\Reports;

use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Report\ReportQuery;

/**
 * The type and language filters of the content reports as SQL on
 * content_items "i" joined to content_types "t", and type names.
 *
 * @internal
 */
final readonly class ContentScope
{
    public function __construct(private ContentTypeRepository $types) {}

    /**
     * Live items (not trashed) matching the query's type and language.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function where(ReportQuery $query): array
    {
        $sql = "i.`deleted_at` IS NULL AND i.`status` <> 'trash'";
        $bindings = [];
        if ($query->type !== null) {
            $sql .= ' AND t.`key` = ?';
            $bindings[] = $query->type;
        }
        if ($query->language !== null) {
            $sql .= ' AND i.`language_code` = ?';
            $bindings[] = $query->language;
        }

        return [$sql, $bindings];
    }

    /**
     * @return array<string, string> type key => name in the locale
     */
    public function names(string $locale): array
    {
        $names = [];
        foreach ($this->types->all() as $type) {
            $names[$type->key] = $type->plural($locale);
        }

        return $names;
    }
}
