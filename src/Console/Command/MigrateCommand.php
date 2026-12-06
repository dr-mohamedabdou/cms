<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Database\Migrations\Migrator;
use Cms\Foundation\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'migrate', description: 'Apply pending database migrations')]
final class MigrateCommand extends Command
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
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Only this source ("core" or "plugin:{slug}")')
            ->addOption('pretend', null, InputOption::VALUE_NONE, 'List pending migrations without running them')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Required to run in production');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $input->getOption('source');
        $source = is_string($source) ? $source : null;

        if ($input->getOption('pretend') === true) {
            $pending = $this->migrator->pending($source);
            if ($pending === []) {
                $io->success('Nothing to migrate.');
            } else {
                $io->listing(array_map(static fn(array $m): string => $m['source'] . '/' . $m['name'], $pending));
            }

            return self::SUCCESS;
        }

        if ($this->app->environment()->isProduction() && $input->getOption('force') !== true) {
            $io->error('The application is in production. Take a backup, then re-run with --force.');

            return self::FAILURE;
        }

        $applied = $this->migrator->migrate($source);
        if ($applied === []) {
            $io->success('Nothing to migrate.');

            return self::SUCCESS;
        }
        $io->listing($applied);
        $io->success(sprintf('Applied %d migration(s).', count($applied)));

        // New code may define new permissions; register them (the command lives in the Auth module).
        $application = $this->getApplication();
        if ($application !== null && $application->has('rbac:sync')) {
            return $application->find('rbac:sync')->run(new ArrayInput([]), $output);
        }

        return self::SUCCESS;
    }
}
