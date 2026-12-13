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

#[AsCommand(name: 'backup:verify', description: 'Read a whole backup and check that it is intact')]
final class BackupVerifyCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('uuid', InputArgument::REQUIRED, 'The backup (see backup:list)')
            ->addPassphraseOptions('The backup is encrypted: ask for its passphrase');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $backup = $this->backups->require($this->argument($input, 'uuid'));
            $passphrase = $this->passphrase($input, $output, false, $backup->encrypted);
            if ($passphrase === false) {
                return Command::INVALID;
            }
            $manifest = $this->backups->verify($backup, $passphrase);
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $tables = $manifest['tables'] ?? [];
        $output->writeln(sprintf('<info>Backup %s is intact: %d tables, made by version %s.</info>', $backup->uuid, is_array($tables) ? count($tables) : 0, $backup->coreVersion));

        return Command::SUCCESS;
    }
}
