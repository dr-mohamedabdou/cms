<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'plugin:uninstall', description: 'Uninstall an inactive plugin (its data too, unless --keep-data)')]
final class PluginUninstallCommand extends PluginCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('keep-data', null, InputOption::VALUE_NONE, 'Keep the plugin\'s tables, settings, files and permissions');
    }

    protected function perform(string $slug, InputInterface $input): string
    {
        $keep = $input->getOption('keep-data') === true;
        $this->plugins->uninstall($slug, $keep);

        return sprintf('Plugin %s was uninstalled%s. Delete extensions/plugins/%s to remove its files.', $slug, $keep ? ' (data kept)' : '', $slug);
    }
}
