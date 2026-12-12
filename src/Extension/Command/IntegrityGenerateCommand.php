<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Integrity\IntegrityChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'integrity:generate', description: 'Write resources/integrity/core.json for a release build')]
final class IntegrityGenerateCommand extends Command
{
    public function __construct(private readonly IntegrityChecker $checker)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->checker->generate();
        $output->writeln(sprintf('<info>Recorded %d core files in %s.</info>', $count, $this->checker->manifestPath()));

        return Command::SUCCESS;
    }
}
