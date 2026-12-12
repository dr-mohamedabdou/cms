<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Lifecycle\PluginManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'extension:sync', description: 'Rebuild storage/extensions/plugins.json from the extensions table')]
final class ExtensionSyncCommand extends Command
{
    public function __construct(private readonly PluginManager $plugins)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $states = $this->plugins->syncState();
        $output->writeln(sprintf('<info>The state file lists %d active plugin(s)%s.</info>', count($states), $states === [] ? '' : ': ' . implode(', ', array_keys($states))));

        return Command::SUCCESS;
    }
}
