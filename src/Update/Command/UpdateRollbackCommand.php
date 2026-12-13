<?php

declare(strict_types=1);

namespace Cms\Update\Command;

use Cms\Update\UpdateException;
use Cms\Update\Updater;
use Cms\Update\UpdateRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'update:rollback', description: 'Undo the last core update: previous files and the database as it was before it')]
final class UpdateRollbackCommand extends Command
{
    public function __construct(private readonly Updater $updater)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Confirm that changes made since the update are lost');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $this->updater->staged() ?? $this->updater->last();
        if ($state === null) {
            $output->writeln('There is no update to roll back.');

            return Command::FAILURE;
        }
        if ($input->getOption('force') !== true) {
            $output->writeln(sprintf('<comment>This puts back version %s and the database as it was before the update (%s UTC); changes made since are lost. Run again with --force.</comment>', $state->from, $state->startedAt));

            return Command::FAILURE;
        }
        try {
            $outcome = $this->updater->rollbackLast();
        } catch (UpdateException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
        if ($outcome->status === UpdateRecord::ROLLED_BACK) {
            $output->writeln(sprintf('<info>Rolled back to %s.</info>', $outcome->from));

            return Command::SUCCESS;
        }
        $output->writeln('<error>The rollback did not complete. See update:status and restore from the backups.</error>');

        return Command::FAILURE;
    }
}
