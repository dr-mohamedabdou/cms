<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand(name: 'plugin:upgrade', description: 'Upgrade a plugin to the newer version on disk')]
final class PluginUpgradeCommand extends PluginCommand
{
    protected function perform(string $slug, InputInterface $input): string
    {
        $record = $this->plugins->upgrade($slug);

        return sprintf('Plugin %s %s is now %s.', $record->slug, $record->version, $record->status);
    }
}
