<?php

declare(strict_types=1);

namespace Cms\Api\Command;

use Cms\Api\Token\ApiTokenService;
use Cms\Api\Token\Scopes;
use Cms\Auth\Command\UserCommand;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'token:create', description: 'Create a personal access token for the content API (shown once)')]
final class TokenCreateCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly ApiTokenService $tokens, private readonly UserRepository $users)
    {
        parent::__construct($translator);
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address of the token\'s user');
        $this->addArgument('name', InputArgument::REQUIRED, 'A name to recognise the token by');
        $this->addOption('scope', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Scope (repeatable): ' . implode(', ', Scopes::ALL));
        $this->addOption('expires', null, InputOption::VALUE_REQUIRED, 'Days until the token expires (1 to ' . ApiTokenService::MAX_DAYS . '; none by default)');
        $this->addOption('ip', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Allowed address or CIDR range (repeatable; any by default)');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $user = $this->users->findByEmail($this->stringArgument($input, 'email'));
        if ($user === null) {
            $output->writeln('<error>There is no user with that email address.</error>');

            return Command::INVALID;
        }
        $expires = $input->getOption('expires');
        if ($expires !== null && (!is_string($expires) || preg_match('/^[0-9]{1,4}$/D', $expires) !== 1)) {
            $output->writeln('<error>--expires must be a number of days.</error>');

            return Command::INVALID;
        }
        $created = $this->tokens->create(
            $user,
            $this->stringArgument($input, 'name'),
            $this->list($input->getOption('scope')),
            $expires === null ? null : (int) $expires,
            $this->list($input->getOption('ip')),
        );
        $output->writeln(sprintf('<info>Created token %s for %s with scopes %s.</info>', $created['token']->uuid, $user->email, implode(', ', $created['token']->scopes)));
        $output->writeln('Copy it now; it is not shown again:');
        $output->writeln($created['secret']);

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function list(mixed $values): array
    {
        $list = [];
        foreach (is_array($values) ? $values : [] as $value) {
            foreach (is_string($value) ? explode(',', $value) : [] as $part) {
                if (trim($part) !== '') {
                    $list[] = trim($part);
                }
            }
        }

        return $list;
    }
}
