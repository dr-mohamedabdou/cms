<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Database\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'migrate:status', description: 'Show applied and pending migrations')]
final class MigrateStatusCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Only this source');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $source = $input->getOption('source');
        $statuses = $this->migrator->status(is_string($source) ? $source : null);

        if ($statuses === []) {
            $io->text('No migrations found.');

            return self::SUCCESS;
        }

        $problems = 0;
        $rows = [];
        foreach ($statuses as $status) {
            $state = $status->applied ? 'applied' : 'pending';
            if ($status->modified) {
                $state .= ' (file changed since applied!)';
                ++$problems;
            } elseif ($status->missingFile) {
                $state .= ' (file missing!)';
                ++$problems;
            }
            $rows[] = [$status->source, $status->name, $state, $status->batch ?? '', $status->appliedAt ?? ''];
        }
        $io->table(['Source', 'Migration', 'Status', 'Batch', 'Applied at (UTC)'], $rows);

        if ($problems > 0) {
            $io->warning(sprintf('%d migration(s) differ from what was applied.', $problems));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
