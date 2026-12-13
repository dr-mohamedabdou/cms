<?php

declare(strict_types=1);

namespace Cms\Backup\Command;

use Cms\Backup\Backup;
use Cms\Backup\BackupException;
use Cms\Backup\BackupService;
use Cms\Backup\BackupSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'backup:create', description: 'Back up the database, or the database and files (--full)')]
final class BackupCreateCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('full', null, InputOption::VALUE_NONE, 'Include media, private files and extensions')
            ->addOption('with-config', null, InputOption::VALUE_NONE, 'Include config/*.php, with the app key (full, encrypted backups only)')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'A note shown in the list')
            ->addPassphraseOptions('Encrypt the backup with a passphrase (asked for)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $passphrase = $this->passphrase($input, $output, true);
        if ($passphrase === false) {
            return Command::INVALID;
        }
        if ($passphrase !== null && mb_strlen($passphrase) < BackupSettings::MIN_PASSPHRASE) {
            $output->writeln(sprintf('<error>The passphrase needs at least %d characters.</error>', BackupSettings::MIN_PASSPHRASE));

            return Command::INVALID;
        }
        $note = $input->getOption('note');
        try {
            $backup = $this->backups->create(
                $input->getOption('full') === true ? Backup::FULL : Backup::DATABASE,
                Backup::MANUAL,
                $passphrase,
                $input->getOption('with-config') === true,
                is_string($note) && $note !== '' ? mb_substr($note, 0, 255) : null,
            );
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $output->writeln(sprintf('<info>Backup %s written: storage/backups/%s (%s%s).</info>', $backup->uuid, $backup->location, self::size($backup->size), $backup->encrypted ? ', encrypted' : ''));
        if ($backup->encrypted) {
            $output->writeln('Keep the passphrase safe: the backup cannot be restored without it.');
        }

        return Command::SUCCESS;
    }
}
