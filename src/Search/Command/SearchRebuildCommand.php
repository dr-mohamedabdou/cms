<?php

declare(strict_types=1);

namespace Cms\Search\Command;

use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\Job\JobWorker;
use Cms\Search\Rebuilder;
use Cms\Search\SearchState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queues a full rebuild of the search index; with --now, also runs the
 * queued jobs until it has finished.
 */
#[AsCommand(name: 'search:rebuild', description: 'Rebuild the search index')]
final class SearchRebuildCommand extends Command
{
    public function __construct(
        private readonly Rebuilder $rebuilder,
        private readonly SearchState $state,
        private readonly JobWorker $worker,
        private readonly JobQueue $queue,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('now', null, InputOption::VALUE_NONE, 'Run the rebuild in this process instead of leaving it to the scheduler');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->rebuilder->request()) {
            $output->writeln('<comment>A rebuild is already queued.</comment>');
        } else {
            $output->writeln('<info>A rebuild was queued.</info>');
        }
        if ($input->getOption('now') === true) {
            // Runs whatever is due, so the rebuild's batches run in order.
            while ($this->rebuilder->pending() && ($job = $this->queue->reserve()) !== null) {
                $this->worker->runJob($job);
            }
            $state = $this->state->get();
            $output->writeln(sprintf('<info>%d documents indexed (%s).</info>', $state['documents'], $state['status']));
        }

        return Command::SUCCESS;
    }
}
