<?php

declare(strict_types=1);

namespace Cms\Health\Command;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Health\HealthService;
use Cms\Health\HealthStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exit code 0 for ok and warn, 1 for fail, so monitoring can run it.
 */
#[AsCommand(name: 'health', description: 'Run the health checks (exit code 1 when one fails)')]
final class HealthCommand extends Command
{
    public function __construct(private readonly HealthService $health, private readonly TranslatorInterface $translator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print the report as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->health->run();
        if ($input->getOption('json') === true) {
            $output->writeln(json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $table = new Table($output);
            $table->setHeaders(['Check', 'Status', 'Details']);
            foreach ($report->checks as $check) {
                $table->addRow([$check->name, $check->status->value, $this->translator->translate($check->messageKey(), $check->parameters, 'en')]);
            }
            $table->render();
            $output->writeln('Status: ' . $report->status()->value);
        }

        return $report->status() === HealthStatus::Fail ? Command::FAILURE : Command::SUCCESS;
    }
}
