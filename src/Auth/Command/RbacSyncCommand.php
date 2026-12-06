<?php

declare(strict_types=1);

namespace Cms\Auth\Command;

use Cms\Auth\Rbac\RbacSynchronizer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'rbac:sync', description: 'Register permissions and system roles defined in code')]
final class RbacSyncCommand extends Command
{
    public function __construct(private readonly RbacSynchronizer $synchronizer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->synchronizer->sync();
        $output->writeln(sprintf(
            '<info>Roles created: %s. Permissions created: %s. Permissions updated: %d.</info>',
            $result['roles_created'] === [] ? 'none' : implode(', ', $result['roles_created']),
            $result['permissions_created'] === [] ? 'none' : implode(', ', $result['permissions_created']),
            $result['permissions_updated'],
        ));
        if ($result['permissions_orphaned'] !== []) {
            $output->writeln('<comment>Permissions no longer defined in code (kept): ' . implode(', ', $result['permissions_orphaned']) . '</comment>');
        }

        return Command::SUCCESS;
    }
}
