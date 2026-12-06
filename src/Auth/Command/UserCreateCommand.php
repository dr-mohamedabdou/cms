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
use Symfony\Component\Console\Question\Question;

#[AsCommand(name: 'user:create', description: 'Create a user with a password (use user:invite to let them choose one)')]
final class UserCreateCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly UserService $users)
    {
        parent::__construct($translator);
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address');
        $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (defaults to the part of the email before @)');
        $this->addOption('role', 'r', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Role slug, e.g. super_admin (repeatable)');
        $this->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Administration language (en or ar)', 'en');
        $this->addOption('password-env', null, InputOption::VALUE_REQUIRED, 'Read the password from this environment variable instead of prompting');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $email = $this->stringArgument($input, 'email');
        $name = $input->getOption('name');
        $name = is_string($name) && $name !== '' ? $name : explode('@', $email)[0];
        $locale = $input->getOption('locale');

        $password = $this->password($input, $output);
        if ($password === null) {
            return Command::INVALID;
        }

        $user = $this->users->create($email, $name, $password, $this->roles($input), is_string($locale) ? $locale : 'en');
        $output->writeln(sprintf('<info>Created user %s (%s).</info>', $user->email, $user->uuid));

        return Command::SUCCESS;
    }

    private function password(InputInterface $input, OutputInterface $output): ?string
    {
        $env = $input->getOption('password-env');
        if (is_string($env) && $env !== '') {
            $value = getenv($env);
            if (!is_string($value) || $value === '') {
                $output->writeln(sprintf('<error>The environment variable %s is not set.</error>', $env));

                return null;
            }

            return $value;
        }
        if (!$input->isInteractive()) {
            $output->writeln('<error>Pass --password-env=VARIABLE when running without a terminal. Passwords are never accepted as arguments.</error>');

            return null;
        }
        $helper = $this->getHelper('question');
        if (!$helper instanceof \Symfony\Component\Console\Helper\QuestionHelper) {
            return null;
        }
        $question = (new Question('Password (at least 12 characters): '))->setHidden(true)->setHiddenFallback(false);
        $first = $helper->ask($input, $output, $question);
        $second = $helper->ask($input, $output, (new Question('Repeat the password: '))->setHidden(true)->setHiddenFallback(false));
        if (!is_string($first) || !is_string($second) || !hash_equals($first, $second)) {
            $output->writeln('<error>The passwords do not match.</error>');

            return null;
        }

        return $first;
    }
}
