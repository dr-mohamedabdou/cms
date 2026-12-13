<?php

declare(strict_types=1);

namespace Cms\Update\Command;

use Cms\Update\UpdateException;
use Cms\Update\Updater;
use Cms\Update\UpdateRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'update:apply', description: 'Verify and apply a signed core update package (rolled back if it fails)')]
final class UpdateApplyCommand extends Command
{
    public function __construct(private readonly Updater $updater)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('package', InputArgument::REQUIRED, 'The .zip package, or the name of one in storage/updates/')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Only verify the package')
            ->addOption('no-finish', null, InputOption::VALUE_NONE, 'Stage the update; finish it later with update:finish');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $package = $input->getArgument('package');
        $package = is_string($package) ? $package : '';
        try {
            $path = is_file($package) ? $package : $this->updater->placedPath($package);
            if ($input->getOption('check') === true) {
                $manifest = $this->updater->inspect($path);
                $output->writeln(sprintf('<info>The package is valid: version %s, replaces %s.</info>', $manifest->version, implode(', ', $manifest->directories)));

                return Command::SUCCESS;
            }
            $outcome = $this->updater->apply($path, null, $input->getOption('no-finish') !== true);
        } catch (UpdateException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
        foreach ($outcome->log as $line) {
            $output->writeln($line, OutputInterface::VERBOSITY_VERBOSE);
        }

        return match ($outcome->status) {
            UpdateRecord::SUCCEEDED => self::say($output, sprintf('<info>Updated from %s to %s.</info>', $outcome->from, $outcome->to), Command::SUCCESS),
            UpdateRecord::STAGED => self::say($output, sprintf('<comment>Version %s is in place. Run bin/cms update:finish to complete it; the site stays in maintenance mode until then.</comment>', $outcome->to), Command::SUCCESS),
            UpdateRecord::ROLLED_BACK => self::say($output, sprintf('<error>The update to %s failed and was rolled back. See update:status for the log.</error>', $outcome->to), Command::FAILURE),
            default => self::say($output, '<error>The update failed and could not be rolled back completely. See update:status and restore from the backups.</error>', Command::FAILURE),
        };
    }

    private static function say(OutputInterface $output, string $message, int $code): int
    {
        $output->writeln($message);

        return $code;
    }
}
