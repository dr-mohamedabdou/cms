<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand(name: 'plugin:install', description: 'Install a plugin found in extensions/plugins (migrations, install())')]
final class PluginInstallCommand extends PluginCommand
{
    protected function perform(string $slug, InputInterface $input): string
    {
        $record = $this->plugins->install($slug);

        return sprintf('Plugin %s %s is now %s.', $record->slug, $record->version, $record->status);
    }
}
