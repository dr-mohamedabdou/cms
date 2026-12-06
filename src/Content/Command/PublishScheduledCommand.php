<?php

declare(strict_types=1);

namespace Cms\Content\Command;

use Cms\Content\Workflow\WorkflowService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Run from cron (cPanel: every five minutes). Pages are already shown or
 * hidden on time without it, because queries check the times; this command
 * brings the stored status in line and records the history.
 */
#[AsCommand(name: 'content:publish-scheduled', description: 'Publish scheduled content and unpublish expired content')]
final class PublishScheduledCommand extends Command
{
    public function __construct(private readonly WorkflowService $workflow)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->workflow->runSchedule();
        $output->writeln(sprintf('<info>Published: %d. Unpublished: %d.</info>', $result['published'], $result['unpublished']));

        return Command::SUCCESS;
    }
}
