<?php

declare(strict_types=1);

namespace Cms\Backup\Command;

use Cms\Backup\BackupException;
use Cms\Backup\BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:delete', description: 'Delete a backup and its file')]
final class BackupDeleteCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('uuid', InputArgument::REQUIRED, 'The backup (see backup:list)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $backup = $this->backups->require($this->argument($input, 'uuid'));
            $this->backups->delete($backup);
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $output->writeln(sprintf('<info>Deleted backup %s.</info>', $backup->uuid));

        return Command::SUCCESS;
    }
}
