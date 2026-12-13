<?php

declare(strict_types=1);

namespace Cms\Backup\Command;

use Cms\Backup\BackupException;
use Cms\Backup\BackupService;
use Cms\Backup\RestoreService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'backup:restore', description: 'Restore a backup (a pre-restore backup is taken first)')]
final class BackupRestoreCommand extends BackupCommand
{
    public function __construct(private readonly BackupService $backups, private readonly RestoreService $restore)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('uuid', InputArgument::REQUIRED, 'The backup (see backup:list)')
            ->addOption('with-config', null, InputOption::VALUE_NONE, 'Also restore config/*.php from the backup')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation')
            ->addPassphraseOptions('The backup is encrypted: ask for its passphrase');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $backup = $this->backups->require($this->argument($input, 'uuid'));
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $passphrase = $this->passphrase($input, $output, false, $backup->encrypted);
        if ($passphrase === false) {
            return Command::INVALID;
        }
        if ($input->getOption('force') !== true) {
            $helper = $input->isInteractive() ? $this->getHelper('question') : null;
            $question = new ConfirmationQuestion(sprintf('Replace the database%s with backup %s from %s UTC? [y/N] ', $backup->type === 'full' ? ' and files' : '', $backup->uuid, $backup->startedAt->format('Y-m-d H:i')), false);
            if (!$input->isInteractive() || !$helper instanceof QuestionHelper || $helper->ask($input, $output, $question) !== true) {
                $output->writeln('Nothing was changed. Pass --force to restore without a prompt.');

                return Command::FAILURE;
            }
        }
        $output->writeln('Restoring; the site is in maintenance mode until this finishes.');
        try {
            $result = $this->restore->restore($backup, $passphrase, $input->getOption('with-config') === true);
        } catch (BackupException $e) {
            return $this->failed($output, $e);
        }
        $output->writeln(sprintf('<info>Restored %d tables (%d rows) and %d files.</info>', $result->tables, $result->rows, $result->files));
        if ($result->preRestore !== null) {
            $output->writeln(sprintf('The previous state was saved as backup %s.', $result->preRestore->uuid));
        }
        if ($result->migrations !== []) {
            $output->writeln(sprintf('Applied %d newer migrations.', count($result->migrations)));
        }
        if ($result->leftoverTables !== []) {
            $output->writeln(sprintf('<comment>These tables are not in the backup and were left as they are: %s</comment>', implode(', ', $result->leftoverTables)));
        }

        return Command::SUCCESS;
    }
}
