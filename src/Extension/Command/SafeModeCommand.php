<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Runtime\SafeMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'safe-mode', description: 'Turn safe mode on or off, or show it (no plugins are loaded while it is on)')]
final class SafeModeCommand extends Command
{
    public function __construct(private readonly SafeMode $safeMode)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('state', InputArgument::OPTIONAL, 'on, off or status', 'status');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $state = $input->getArgument('state');
        if ($state === 'on') {
            $this->safeMode->enable();
        } elseif ($state === 'off') {
            $this->safeMode->disable();
            if ($this->safeMode->forcedByEnvironment()) {
                $output->writeln('<comment>CMS_SAFE_MODE=1 is set in the environment, so safe mode stays on until it is removed.</comment>');
            }
        } elseif ($state !== 'status') {
            $output->writeln('<error>Use "on", "off" or "status".</error>');

            return Command::INVALID;
        }
        $output->writeln($this->safeMode->enabled() ? '<comment>Safe mode is on: no plugin is loaded.</comment>' : '<info>Safe mode is off.</info>');

        return Command::SUCCESS;
    }
}
