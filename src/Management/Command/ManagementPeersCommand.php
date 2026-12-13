<?php

declare(strict_types=1);

namespace Cms\Management\Command;

use Cms\Management\Fingerprints;
use Cms\Management\PairingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'management:peers', description: 'List the central platforms paired with this site')]
final class ManagementPeersCommand extends Command
{
    public function __construct(private readonly PairingService $pairing)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $peers = $this->pairing->peers();
        if ($peers === []) {
            $output->writeln('No central platform is paired.');

            return Command::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['UUID', 'Platform', 'Status', 'Scopes', 'Key fingerprint', 'Last seen (UTC)']);
        foreach ($peers as $peer) {
            $table->addRow([
                $peer->uuid,
                $peer->name . ' (' . $peer->platformId . ')',
                $peer->status,
                implode(', ', $peer->scopes),
                Fingerprints::grouped($peer->keyFingerprint()),
                $peer->lastSeenAt?->format('Y-m-d H:i:s') ?? '-',
            ]);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
