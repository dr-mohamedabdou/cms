<?php

declare(strict_types=1);

namespace Cms\Maintenance\Command;

use Cms\Maintenance\MaintenanceMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'up', description: 'End maintenance mode')]
final class UpCommand extends Command
{
    public function __construct(private readonly MaintenanceMode $mode)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->mode->deactivate();
        $output->writeln('<info>Maintenance mode is off.</info>');

        return Command::SUCCESS;
    }
}
