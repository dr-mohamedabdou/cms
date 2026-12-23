<?php

declare(strict_types=1);

namespace Cms\Sdk;

use Cms\Extension\Plugin\ManifestValidator;
use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;

/**
 * Adds a migration to a plugin (make:migration, ADR-037):
 * migrations/{UTC time}_{name}.php returning a PluginMigration. A name that
 * starts with "create_" gets a table to start from; any other name gets
 * empty up() and down().
 *
 * @internal
 */
final readonly class MigrationScaffolder
{
    public function __construct(private Paths $paths, private ClockInterface $clock) {}

    /**
     * @return array{files: list<string>, needs_capability: bool}
     */
    public function create(string $slug, string $name): array
    {
        if (preg_match(Names::LOCAL, $name) !== 1) {
            throw new ScaffoldException(sprintf('"%s" is not a valid migration name: use lower-case letters, digits and underscores, starting with a letter, such as create_events.', $name));
        }
        $directory = $this->paths->extensions('plugins/' . $slug);
        if (!ManifestValidator::slugIsValid($slug) || !is_dir($directory)) {
            throw new ScaffoldException(sprintf('There is no plugin "%s" in extensions/plugins.', $slug));
        }
        $manifest = ManifestValidator::load($directory)['manifest'];
        if ($manifest === null) {
            throw new ScaffoldException(sprintf('The manifest of "%s" is not valid; fix it first.', $slug));
        }
        foreach (glob($directory . '/migrations/*_' . $name . '.php') ?: [] as $existing) {
            throw new ScaffoldException(sprintf('The plugin already has a migration named "%s" (%s).', $name, basename($existing)));
        }
        $file = 'migrations/' . $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y_m_d_His') . '_' . $name . '.php';
        $scaffold = new Scaffold($directory);
        $scaffold->create($file, self::body($name));

        return ['files' => $scaffold->write(), 'needs_capability' => !in_array('database', $manifest->capabilities, true)];
    }

    private static function body(string $name): string
    {
        if (preg_match('/^create_([a-z][a-z0-9_]*)$/D', $name, $m) === 1) {
            $table = var_export($m[1], true);

            return <<<PHP
                <?php

                declare(strict_types=1);

                use Cms\\Extension\\Api\\Database\\PluginMigration;
                use Cms\\Extension\\Api\\Database\\Schema;
                use Cms\\Extension\\Api\\Database\\Table;

                // The table is prefixed {prefix}p_{slug}_ automatically. Public identifiers
                // are UUIDs and times are UTC (docs/PLUGIN_DEVELOPMENT.md §7).
                return new class extends PluginMigration {
                    public function up(Schema \$schema): void
                    {
                        \$schema->create({$table}, static function (Table \$table): void {
                            \$table->id();
                            \$table->uuid();
                            \$table->string('title');
                            \$table->timestamps();
                        });
                    }

                    public function down(Schema \$schema): void
                    {
                        \$schema->drop({$table});
                    }
                };

                PHP;
        }

        return <<<'PHP'
            <?php

            declare(strict_types=1);

            use Cms\Extension\Api\Database\PluginMigration;
            use Cms\Extension\Api\Database\Schema;

            // See docs/PLUGIN_DEVELOPMENT.md §7: Schema offers create, alter, drop and hasTable.
            return new class extends PluginMigration {
                public function up(Schema $schema): void
                {
                }

                public function down(Schema $schema): void
                {
                }
            };

            PHP;
    }
}
