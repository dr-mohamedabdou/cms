<?php

declare(strict_types=1);

namespace Cms\Auth\Command;

use Cms\Auth\InvitationService;
use Cms\Contracts\I18n\TranslatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'user:invite', description: 'Invite a user by email; they choose their own password')]
final class UserInviteCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly InvitationService $invitations)
    {
        parent::__construct($translator);
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address');
        $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (defaults to the part of the email before @)');
        $this->addOption('role', 'r', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Role slug (repeatable)');
        $this->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Language of the invitation and the administration (en or ar)', 'en');
        $this->addOption('show-link', null, InputOption::VALUE_NONE, 'Print the invitation link (for when email is not configured)');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $email = $this->stringArgument($input, 'email');
        $name = $input->getOption('name');
        $locale = $input->getOption('locale');
        $result = $this->invitations->invite(
            $email,
            is_string($name) && $name !== '' ? $name : explode('@', $email)[0],
            $this->roles($input),
            is_string($locale) ? $locale : 'en',
        );
        $output->writeln(sprintf('<info>Invited %s (%s).</info>', $result['user']->email, $result['user']->uuid));
        if (!$result['sent']) {
            $output->writeln('<comment>The invitation email could not be sent; see the log. Share the link with --show-link instead.</comment>');
        }
        if ($input->getOption('show-link') === true) {
            $output->writeln('Invitation link (valid for 7 days, single use): ' . $result['url']);
        }

        return Command::SUCCESS;
    }
}
