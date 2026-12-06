<?php

declare(strict_types=1);

namespace Cms\Database\Migrations;

use Cms\Database\Connection;
use Cms\Database\Schema\Schema;

/**
 * Base class for migrations. A migration file is named
 * YYYY_MM_DD_HHMMSS_description.php and returns an instance:
 *
 *     return new class extends Migration {
 *         public function up(Schema $schema, Connection $db): void { ... }
 *         public function down(Schema $schema, Connection $db): void { ... }
 *     };
 *
 * Omit down() for an irreversible migration; rolling it back then fails loudly.
 * Schema changes inside a minor release must be backward compatible
 * (expand → migrate → contract), see docs/DATABASE_SCHEMA.md §1.
 */
abstract class Migration
{
    abstract public function up(Schema $schema, Connection $db): void;

    public function down(Schema $schema, Connection $db): void
    {
        throw new IrreversibleMigrationException(static::class . ' cannot be rolled back.');
    }

    final public function isReversible(): bool
    {
        return (new \ReflectionMethod($this, 'down'))->getDeclaringClass()->getName() !== self::class;
    }
}
