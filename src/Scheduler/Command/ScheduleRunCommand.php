<?php

declare(strict_types=1);

namespace Cms\Scheduler\Command;

use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRegistry;
use Cms\Scheduler\TaskRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Run from cron every minute (cPanel: "* * * * *"). Runs the tasks that are
 * due within a budget of under a minute, so runs do not pile up.
 */
#[AsCommand(name: 'schedule:run', description: 'Run the scheduled tasks that are due (from cron, every minute)')]
final class ScheduleRunCommand extends Command
{
    public const int BUDGET = 50;

    public function __construct(private readonly Scheduler $scheduler, private readonly TaskRegistry $tasks)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('task', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Run this task now, whether or not it is due (repeatable)')
            ->addOption('budget', null, InputOption::VALUE_REQUIRED, 'Seconds the run may take', (string) self::BUDGET);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $only */
        $only = $input->getOption('task');
        foreach ($only as $name) {
            if ($this->tasks->find($name) === null) {
                $output->writeln(sprintf('<error>There is no task named "%s". See schedule:list.</error>', $name));

                return Command::INVALID;
            }
        }
        $budget = $input->getOption('budget');
        if (!is_string($budget) || preg_match('/^[1-9][0-9]{0,4}$/D', $budget) !== 1) {
            $output->writeln('<error>The budget is a number of seconds.</error>');

            return Command::INVALID;
        }
        $results = $this->scheduler->run((int) $budget, $only === [] ? TaskRun::CRON : TaskRun::MANUAL, $only === [] ? null : $only);
        if ($results === null) {
            $output->writeln('<comment>Another scheduler run is in progress.</comment>');

            return Command::SUCCESS;
        }
        $failed = false;
        foreach ($results as $name => $result) {
            if ($result['status'] === 'failed') {
                $failed = true;
                $output->writeln(sprintf('<error>%s: failed: %s</error>', $name, $result['error'] ?? ''));
            } else {
                $output->writeln(sprintf('%s: %s', $name, $result['summary'] ?? 'done'), OutputInterface::VERBOSITY_VERBOSE);
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
