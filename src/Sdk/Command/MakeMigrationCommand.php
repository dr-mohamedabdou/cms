<?php

declare(strict_types=1);

namespace Cms\Sdk\Command;

use Cms\Foundation\Application;
use Cms\Sdk\MigrationScaffolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand(name: 'make:migration', description: 'Add a migration to a plugin (development only)')]
final class MakeMigrationCommand extends ScaffoldCommand
{
    public function __construct(Application $app, private readonly MigrationScaffolder $scaffolder)
    {
        parent::__construct($app);
    }

    protected function configure(): void
    {
        $this->addArgument('plugin', InputArgument::REQUIRED, 'The plugin\'s slug');
        $this->addArgument('name', InputArgument::REQUIRED, 'What the migration does, such as create_events');
    }

    protected function generate(InputInterface $input): array
    {
        $plugin = self::argument($input, 'plugin');
        $result = $this->scaffolder->create($plugin, self::argument($input, 'name'));
        $lines = ['Added the migration:', ...self::listing('extensions/plugins/' . $plugin, $result['files'])];
        if ($result['needs_capability']) {
            $lines[] = 'Add the database capability to the plugin\'s manifest: migrations need it.';
        }
        $lines[] = 'It runs when the plugin is installed, or upgraded to a higher version (plugin:upgrade).';

        return $lines;
    }
}
