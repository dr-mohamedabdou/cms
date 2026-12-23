<?php

declare(strict_types=1);

namespace Cms\Report\Command;

use Cms\Contracts\Validation\ValidationException;
use Cms\Report\ReportNotFound;
use Cms\Report\ReportRegistry;
use Cms\Report\ReportService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exports a report table with no row limit (ADR-036). It runs as the system
 * actor and is audited like an export from the browser.
 */
#[AsCommand(name: 'report:export', description: 'Export a report table as CSV or JSON Lines')]
final class ReportExportCommand extends Command
{
    private const array FILTERS = ['from', 'to', 'group', 'type', 'language', 'days', 'action', 'actor-type', 'actor', 'subject-type'];

    public function __construct(private readonly ReportService $reports, private readonly ReportRegistry $registry)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('report', InputArgument::REQUIRED, 'The report key, such as audit or content_overview')
            ->addArgument('table', InputArgument::REQUIRED, 'The table key, such as entries')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'csv or jsonl', 'csv')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write to this file instead of the standard output')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Language of the CSV headings', 'en');
        foreach (self::FILTERS as $filter) {
            $this->addOption($filter, null, InputOption::VALUE_REQUIRED, 'Filter: ' . $filter, '');
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = self::text($input->getArgument('report'));
        $filters = [];
        foreach (self::FILTERS as $filter) {
            $filters[str_replace('-', '_', $filter)] = self::text($input->getOption($filter));
        }
        try {
            $export = $this->reports->export($report, self::text($input->getArgument('table')), self::text($input->getOption('format')), $filters, self::text($input->getOption('locale')), null);
        } catch (ReportNotFound $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error> Reports: ' . implode(', ', array_map(static fn($d): string => $d->key, $this->registry->all())));

            return Command::INVALID;
        } catch (ValidationException $e) {
            $output->writeln('<error>Invalid option: ' . implode(', ', array_keys($e->errors)) . '</error>');

            return Command::INVALID;
        }
        $target = $input->getOption('output');
        $handle = is_string($target) && $target !== '' ? @fopen($target, 'wb') : fopen('php://stdout', 'wb');
        if ($handle === false) {
            $output->writeln('<error>Cannot write to that file.</error>');

            return Command::FAILURE;
        }
        foreach ($export['chunks'] as $chunk) {
            fwrite($handle, $chunk);
        }
        fclose($handle);
        if (is_string($target) && $target !== '') {
            $output->writeln(sprintf('%d rows written to %s.', $export['rows'], $target));
        }

        return Command::SUCCESS;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
