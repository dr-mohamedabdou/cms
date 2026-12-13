<?php

declare(strict_types=1);

namespace Cms\Backup;

/**
 * @internal
 */
final readonly class RestoreResult
{
    /**
     * @param list<string> $leftoverTables tables of this site that the backup does not have (left in place)
     * @param list<string> $migrations migrations run after loading
     */
    public function __construct(
        public Backup $backup,
        public ?Backup $preRestore,
        public int $tables,
        public int $rows,
        public int $files,
        public array $leftoverTables,
        public array $migrations,
    ) {}
}
