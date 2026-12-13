<?php

declare(strict_types=1);

namespace Cms\Scheduler\Command;

use Cms\Scheduler\SchedulerLock;
use Cms\Scheduler\TaskRegistry;
use Cms\Scheduler\TaskStateRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'schedule:list', description: 'List the scheduled tasks and when they last and next run')]
final class ScheduleListCommand extends Command
{
    public function __construct(
        private readonly TaskRegistry $tasks,
        private readonly TaskStateRepository $states,
        private readonly SchedulerLock $lock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $states = $this->states->all();
        $table = new Table($output);
        $table->setHeaders(['Task', 'Frequency', 'Last run (UTC)', 'Status', 'Next run (UTC)', 'Runs', 'Failures']);
        foreach ($this->tasks->all() as $name => $task) {
            $state = $states[$name] ?? null;
            $table->addRow([
                $name,
                $task->frequency->value,
                $state?->lastStartedAt?->format('Y-m-d H:i:s') ?? '',
                $state->lastStatus ?? '',
                $state?->nextRunAt?->format('Y-m-d H:i:s') ?? 'due',
                (string) ($state->runCount ?? 0),
                (string) ($state->failureCount ?? 0),
            ]);
        }
        $table->render();
        $beat = $this->lock->heartbeat();
        $output->writeln($beat === null
            ? '<comment>The scheduler has not run yet. Add the cron line from INSTALLATION.md.</comment>'
            : sprintf('Last scheduler run: %s UTC (%s).', $beat['at']->format('Y-m-d H:i:s'), $beat['trigger']));

        return Command::SUCCESS;
    }
}
