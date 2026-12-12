<?php

declare(strict_types=1);

namespace Cms\StarterPack\Command;

use Cms\StarterPack\StarterPackService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pack:list', description: 'List the starter packs in extensions/starter-packs')]
final class PackListCommand extends Command
{
    public function __construct(private readonly StarterPackService $packs)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        foreach ($this->packs->packs() as $entry) {
            $pack = $entry['pack'];
            $status = match (true) {
                $entry['error'] !== null => 'invalid: ' . $entry['error']->getMessage(),
                $entry['record'] !== null => 'applied ' . $entry['record']->installedAt->format('Y-m-d') . ($entry['samples'] > 0 ? sprintf(' (%d sample items)', $entry['samples']) : ''),
                default => 'available',
            };
            $rows[] = [$entry['slug'], $pack->version ?? '', $pack?->nameIn('en') ?? '', $status];
        }
        if ($rows === []) {
            $output->writeln('No starter packs found.');

            return Command::SUCCESS;
        }
        (new Table($output))->setHeaders(['Slug', 'Version', 'Name', 'Status'])->setRows($rows)->render();
        $pending = $this->packs->pending();
        if ($pending !== null) {
            $output->writeln(sprintf('Chosen during installation and not applied yet: %s. Run pack:apply --pending.', $pending['slug']));
        }

        return Command::SUCCESS;
    }
}
