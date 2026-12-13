<?php

declare(strict_types=1);

namespace Cms\Backup\Command;

use Cms\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:list', description: 'List the backups')]
final class BackupListCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        foreach ($this->backups->list() as $backup) {
            $rows[] = [
                $backup->uuid,
                $backup->startedAt->format('Y-m-d H:i'),
                $backup->type . ($backup->includesConfig ? '+config' : ''),
                $backup->trigger,
                $backup->status,
                $backup->succeeded() ? self::size($backup->size) : '',
                $backup->encrypted ? 'yes' : 'no',
                $backup->coreVersion,
            ];
        }
        if ($rows === []) {
            $output->writeln('There are no backups yet. Create one with backup:create.');

            return Command::SUCCESS;
        }
        (new Table($output))->setHeaders(['UUID', 'Started (UTC)', 'Type', 'Trigger', 'Status', 'Size', 'Encrypted', 'Version'])->setRows($rows)->render();

        return Command::SUCCESS;
    }
}
