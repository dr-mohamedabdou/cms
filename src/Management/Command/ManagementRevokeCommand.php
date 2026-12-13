<?php

declare(strict_types=1);

namespace Cms\Management\Command;

use Cms\Management\ManagementException;
use Cms\Management\PairingService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'management:revoke', description: 'Unpair a central platform at once')]
final class ManagementRevokeCommand extends Command
{
    public function __construct(private readonly PairingService $pairing)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('uuid', InputArgument::REQUIRED, 'The peer UUID (see management:peers)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $uuid = $input->getArgument('uuid');
        try {
            $this->pairing->revoke(is_string($uuid) ? $uuid : '');
        } catch (ManagementException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
        $output->writeln('<info>The platform is unpaired; its requests are refused from now on.</info>');

        return Command::SUCCESS;
    }
}
