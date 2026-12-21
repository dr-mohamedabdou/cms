<?php

declare(strict_types=1);

namespace Cms\Search\Command;

use Cms\Search\BackendRegistry;
use Cms\Search\SearchState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'search:status', description: 'Show the state of the search index')]
final class SearchStatusCommand extends Command
{
    public function __construct(private readonly SearchState $state, private readonly BackendRegistry $backends)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $this->state->get();
        $output->writeln(sprintf('Backend: %s (available: %s)', $this->backends->selected()->key(), implode(', ', array_keys($this->backends->all()))));
        $output->writeln(sprintf('Index: %s, %d documents', $state['status'], $this->backends->database()->count()));
        $output->writeln('Last full build: ' . ($state['finished_at']?->format(\DATE_ATOM) ?? 'never'));

        return Command::SUCCESS;
    }
}
