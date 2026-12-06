<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Install\LockFile;
use Cms\Platform\Identity\IdentityRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'install:lock', description: 'Restore storage/installed.lock for an installed site')]
final class InstallLockCommand extends Command
{
    public function __construct(private readonly LockFile $lock, private readonly IdentityRepository $identities)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->lock->exists()) {
            $output->writeln('The lock file already exists.');

            return Command::SUCCESS;
        }
        $identity = $this->identities->find();
        if ($identity === null) {
            $output->writeln('<error>This site has no installation identity; run the installer instead.</error>');

            return Command::FAILURE;
        }
        $this->lock->write($identity->uuid, $identity->installedAt);
        $output->writeln('<info>Restored storage/installed.lock for installation ' . $identity->uuid . '.</info>');

        return Command::SUCCESS;
    }
}
