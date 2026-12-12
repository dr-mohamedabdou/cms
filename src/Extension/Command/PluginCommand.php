<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\ExtensionException;
use Cms\Extension\Lifecycle\PluginManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared shape of the plugin lifecycle commands: one slug argument, errors
 * printed with their message key.
 *
 * @internal
 */
abstract class PluginCommand extends Command
{
    public function __construct(protected readonly PluginManager $plugins)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'The plugin slug (its directory in extensions/plugins)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = $input->getArgument('slug');
        if (!is_string($slug)) {
            return Command::INVALID;
        }
        try {
            $output->writeln('<info>' . $this->perform($slug, $input) . '</info>');
        } catch (ExtensionException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        } catch (AuthorizationException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Runs the step and returns the line to print.
     *
     * @throws ExtensionException
     */
    abstract protected function perform(string $slug, InputInterface $input): string;
}
