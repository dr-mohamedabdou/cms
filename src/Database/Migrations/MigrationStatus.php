<?php

declare(strict_types=1);

namespace Cms\Database\Migrations;

final readonly class MigrationStatus
{
    public function __construct(
        public string $source,
        public string $name,
        public bool $applied,
        public ?int $batch,
        public ?string $appliedAt,
        /** The file changed after it was applied (or the file is missing). */
        public bool $modified,
        public bool $missingFile,
    ) {}
}
