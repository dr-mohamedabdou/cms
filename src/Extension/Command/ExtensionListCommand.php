<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\ExtensionRepository;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Extension\Runtime\SafeMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'extension:list', description: 'List the plugins on disk and their state')]
final class ExtensionListCommand extends Command
{
    public function __construct(
        private readonly PluginDiscovery $discovery,
        private readonly ExtensionRepository $records,
        private readonly SafeMode $safeMode,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->safeMode->enabled()) {
            $output->writeln('<comment>Safe mode is on: no plugin is loaded.</comment>');
        }
        $records = $this->records->all('plugin');
        $rows = [];
        foreach ($this->discovery->all() as $slug => $found) {
            $record = $records[$slug] ?? null;
            unset($records[$slug]);
            $manifest = $found['manifest'];
            $rows[] = [
                $slug,
                $manifest === null ? '-' : $manifest->version,
                $record === null ? '-' : $record->version,
                $manifest === null ? 'invalid manifest' : ($record === null ? 'not installed' : $record->status),
                $record === null ? '-' : $record->signatureStatus,
            ];
        }
        foreach ($records as $slug => $record) {
            $rows[] = [$slug, '-', $record->version, $record->status . ' (files missing)', $record->signatureStatus];
        }
        (new Table($output))->setHeaders(['Plugin', 'On disk', 'Installed', 'Status', 'Signature'])->setRows($rows)->render();

        return Command::SUCCESS;
    }
}
