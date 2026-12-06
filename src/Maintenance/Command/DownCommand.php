<?php

declare(strict_types=1);

namespace Cms\Maintenance\Command;

use Cms\Maintenance\MaintenanceMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'down', description: 'Put the site into maintenance mode (HTTP 503)')]
final class DownCommand extends Command
{
    public function __construct(private readonly MaintenanceMode $mode)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Retry-After seconds', '300');
        $this->addOption('allow', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Client IP that still sees the site');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $retry = $input->getOption('retry');
        $allow = $input->getOption('allow');
        if (!is_string($retry) || !ctype_digit($retry) || !is_array($allow)) {
            $output->writeln('<error>--retry must be a number of seconds.</error>');

            return Command::INVALID;
        }

        try {
            $this->mode->activate((int) $retry, array_values(array_filter($allow, is_string(...))));
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }
        $output->writeln('<info>Maintenance mode is on.</info> Run "php bin/cms up" to end it.');

        return Command::SUCCESS;
    }
}
