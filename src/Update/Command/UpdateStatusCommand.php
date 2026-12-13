<?php

declare(strict_types=1);

namespace Cms\Update\Command;

use Cms\Foundation\Version;
use Cms\Update\Updater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'update:status', description: 'Show the version, a staged update and the update history')]
final class UpdateStatusCommand extends Command
{
    public function __construct(private readonly Updater $updater)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('log', null, InputOption::VALUE_NONE, 'Print the log of the last update');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Version: ' . Version::CORE);
        $staged = $this->updater->staged();
        if ($staged !== null) {
            $output->writeln(sprintf('<comment>Version %s is waiting to finish: run update:finish.</comment>', $staged->to));
        }
        $history = $this->updater->history();
        $rows = [];
        foreach ($history as $record) {
            $rows[] = [$record->startedAt->format('Y-m-d H:i'), $record->fromVersion . ' → ' . $record->toVersion, $record->status, $record->keyId];
        }
        if ($rows !== []) {
            (new Table($output))->setHeaders(['Started (UTC)', 'Versions', 'Status', 'Signed by'])->setRows($rows)->render();
        }
        if ($input->getOption('log') === true && $history !== []) {
            $output->writeln((string) $history[0]->log);
        }

        return Command::SUCCESS;
    }
}
