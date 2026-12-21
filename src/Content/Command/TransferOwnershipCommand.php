<?php

declare(strict_types=1);

namespace Cms\Content\Command;

use Cms\Auth\Command\UserCommand;
use Cms\Auth\User\UserService;
use Cms\Content\OwnershipService;
use Cms\Contracts\I18n\TranslatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Gives every item a user owns to another active user (ADR-035), for
 * example before an account is suspended.
 */
#[AsCommand(name: 'content:transfer', description: 'Give the content one user owns to another user')]
final class TransferOwnershipCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly UserService $users, private readonly OwnershipService $ownership)
    {
        parent::__construct($translator);
    }

    protected function configure(): void
    {
        $this->addArgument('from', InputArgument::REQUIRED, 'Current owner: email address or UUID');
        $this->addArgument('to', InputArgument::REQUIRED, 'New owner (an active user): email address or UUID');
        $this->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Only items of this content type (its key)');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $from = $this->users->findByEmailOrUuid($this->stringArgument($input, 'from'));
        $to = $this->users->findByEmailOrUuid($this->stringArgument($input, 'to'));
        $type = $input->getOption('type');
        $count = $this->ownership->transferAll($from->uuid, $to->uuid, is_string($type) && $type !== '' ? $type : null);
        $output->writeln(sprintf('<info>%d item(s) moved from %s to %s.</info>', $count, $from->email, $to->email));

        return Command::SUCCESS;
    }
}
