<?php

declare(strict_types=1);

namespace Cms\Update\Command;

use Cms\Update\UpdateException;
use Cms\Update\Updater;
use Cms\Update\UpdateRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'update:finish', description: 'Finish a staged core update (migrations, health checks); rolls back on failure')]
final class UpdateFinishCommand extends Command
{
    public function __construct(private readonly Updater $updater)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $outcome = $this->updater->finish();
        } catch (UpdateException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
        foreach ($outcome->log as $line) {
            $output->writeln($line, OutputInterface::VERBOSITY_VERBOSE);
        }
        if ($outcome->status === UpdateRecord::SUCCEEDED) {
            $output->writeln(sprintf('<info>Updated from %s to %s.</info>', $outcome->from, $outcome->to));

            return Command::SUCCESS;
        }
        $output->writeln(sprintf('<error>The update to %s failed and was %s.</error>', $outcome->to, $outcome->status === UpdateRecord::ROLLED_BACK ? 'rolled back' : 'not rolled back completely'));

        return Command::FAILURE;
    }
}
