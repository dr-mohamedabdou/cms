<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Foundation\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'migrate:rollback', description: 'Roll back the most recent migration batch(es)')]
final class MigrateRollbackCommand extends Command
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly Application $app,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Source to roll back', MigrationSource::CORE)
            ->addOption('steps', null, InputOption::VALUE_REQUIRED, 'Number of batches', '1')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Required to run in production');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $steps = $input->getOption('steps');
        if (!is_string($steps) || preg_match('/^[1-9]\d*$/D', $steps) !== 1) {
            $io->error('--steps must be a positive integer.');

            return self::INVALID;
        }
        if ($this->app->environment()->isProduction() && $input->getOption('force') !== true) {
            $io->error('The application is in production. Take a backup, then re-run with --force.');

            return self::FAILURE;
        }
        $source = $input->getOption('source');

        $rolledBack = $this->migrator->rollback(is_string($source) ? $source : MigrationSource::CORE, (int) $steps);
        if ($rolledBack === []) {
            $io->success('Nothing to roll back.');

            return self::SUCCESS;
        }
        $io->listing($rolledBack);
        $io->success(sprintf('Rolled back %d migration(s).', count($rolledBack)));

        return self::SUCCESS;
    }
}
