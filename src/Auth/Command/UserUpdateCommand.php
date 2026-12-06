<?php

declare(strict_types=1);

namespace Cms\Auth\Command;

use Cms\Auth\User\UserService;
use Cms\Contracts\I18n\TranslatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'user:update', description: 'Unlock, suspend or activate a user, reset their 2FA, or set their roles')]
final class UserUpdateCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly UserService $users)
    {
        parent::__construct($translator);
    }

    protected function configure(): void
    {
        $this->addArgument('user', InputArgument::REQUIRED, 'Email address or UUID');
        $this->addOption('unlock', null, InputOption::VALUE_NONE, 'Clear failed sign-ins and the lock');
        $this->addOption('suspend', null, InputOption::VALUE_NONE, 'Suspend the account');
        $this->addOption('activate', null, InputOption::VALUE_NONE, 'Reactivate a suspended account');
        $this->addOption('reset-2fa', null, InputOption::VALUE_NONE, 'Turn off two-step verification (lost device)');
        $this->addOption('role', 'r', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Replace the roles (repeatable)');
        $this->addOption('no-roles', null, InputOption::VALUE_NONE, 'Remove every role');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $user = $this->users->findByEmailOrUuid($this->stringArgument($input, 'user'));
        $done = [];
        if ($input->getOption('suspend') === true && $input->getOption('activate') === true) {
            $output->writeln('<error>Choose --suspend or --activate, not both.</error>');

            return Command::INVALID;
        }
        $roles = $this->roles($input);
        if ($roles !== [] || $input->getOption('no-roles') === true) {
            $this->users->setRoles($user->uuid, $roles);
            $done[] = 'roles set to ' . ($roles === [] ? '(none)' : implode(', ', $roles));
        }
        if ($input->getOption('unlock') === true) {
            $this->users->unlock($user->uuid);
            $done[] = 'unlocked';
        }
        if ($input->getOption('reset-2fa') === true) {
            $this->users->resetTwoFactor($user->uuid);
            $done[] = 'two-step verification reset';
        }
        if ($input->getOption('suspend') === true) {
            $this->users->suspend($user->uuid);
            $done[] = 'suspended';
        }
        if ($input->getOption('activate') === true) {
            $this->users->activate($user->uuid);
            $done[] = 'activated';
        }
        if ($done === []) {
            $output->writeln('<comment>Nothing to do: pass --unlock, --suspend, --activate, --reset-2fa, --role or --no-roles.</comment>');

            return Command::INVALID;
        }
        $output->writeln(sprintf('<info>%s: %s.</info>', $user->email, implode('; ', $done)));

        return Command::SUCCESS;
    }
}
