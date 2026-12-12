<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand(name: 'plugin:activate', description: 'Activate an installed plugin and grant the capabilities it requests')]
final class PluginActivateCommand extends PluginCommand
{
    protected function perform(string $slug, InputInterface $input): string
    {
        $record = $this->plugins->activate($slug);

        return sprintf('Plugin %s %s is now %s.', $record->slug, $record->version, $record->status);
    }
}
