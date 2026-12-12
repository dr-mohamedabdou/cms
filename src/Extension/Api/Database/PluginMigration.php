<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * Base class for a plugin migration. A file in the plugin's migrations/
 * directory is named YYYY_MM_DD_HHMMSS_description.php and returns an
 * instance:
 *
 *     return new class extends PluginMigration {
 *         public function up(Schema $schema): void { $schema->create('notes', function (Table $t): void { ... }); }
 *         public function down(Schema $schema): void { $schema->drop('notes'); }
 *     };
 *
 * @api
 */
abstract class PluginMigration
{
    abstract public function up(Schema $schema): void;

    public function down(Schema $schema): void
    {
        throw new \LogicException(static::class . ' cannot be rolled back.');
    }

    final public function isReversible(): bool
    {
        return (new \ReflectionMethod($this, 'down'))->getDeclaringClass()->getName() !== self::class;
    }
}
