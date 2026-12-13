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

#[AsCommand(name: 'backup:import', description: 'Check a backup file made elsewhere and add it to the list')]
final class BackupImportCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'The .cmsbak file')
            ->addPassphraseOptions('The backup is encrypted: ask for its passphrase');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $this->argument($input, 'file');
        if (!is_file($file) || !is_readable($file)) {
            $output->writeln('<error>The file cannot be read.</error>');

            return Command::INVALID;
        }
        $passphrase = $this->passphrase($input, $output, false);
        if ($passphrase === false) {
            return Command::INVALID;
        }
        try {
            $backup = $this->backups->import($file, $passphrase);
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $output->writeln(sprintf('<info>Imported as backup %s. Restore it with backup:restore %s.</info>', $backup->uuid, $backup->uuid));

        return Command::SUCCESS;
    }
}
