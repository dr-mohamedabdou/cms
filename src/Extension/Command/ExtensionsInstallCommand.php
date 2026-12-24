<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Marketplace\MarketplaceInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[AsCommand(name: 'extensions:install', description: 'Install a plugin or theme from a configured registry (it is not activated)')]
final class ExtensionsInstallCommand extends Command
{
    public function __construct(private readonly MarketplaceInstaller $installer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'The package slug')
            ->addOption('theme', null, InputOption::VALUE_NONE, 'The package is a theme')
            ->addOption('release', null, InputOption::VALUE_REQUIRED, 'A listed version (default: the newest that suits this site)')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Use this package file instead of downloading it (it is checked the same way)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = $input->getArgument('slug');
        $version = $input->getOption('release');
        $file = $input->getOption('file');
        if (!is_string($slug)) {
            return Command::INVALID;
        }
        $copy = null;
        try {
            // The installer deletes the file it is given: give it a copy.
            if (is_string($file)) {
                $copy = tempnam(sys_get_temp_dir(), 'cms-pkg-');
                if ($copy === false) {
                    $copy = null;
                }
                if ($copy === null || !is_file($file) || !copy($file, $copy)) {
                    $output->writeln('<error>The package file cannot be read.</error>');

                    return Command::FAILURE;
                }
            }
            $result = $this->installer->install($input->getOption('theme') === true ? 'theme' : 'plugin', $slug, is_string($version) ? $version : null, $copy);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        } finally {
            if (is_string($copy)) {
                @unlink($copy);
            }
        }
        $output->writeln(sprintf('<info>%s %s %s installed from %s.%s</info>', ucfirst($result->type), $result->slug, $result->version, $result->registry, $result->type === 'plugin' ? ' Activate it with bin/cms plugin:activate ' . $result->slug . '.' : ''));

        return Command::SUCCESS;
    }
}
