<?php

declare(strict_types=1);

namespace Cms\Auth\Command;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared error reporting for the user:* commands. They run as the system
 * actor, through the same services (authorization, policies, audit) as the web.
 */
abstract class UserCommand extends Command
{
    public function __construct(protected readonly TranslatorInterface $translator)
    {
        parent::__construct();
    }

    abstract protected function handle(InputInterface $input, OutputInterface $output): int;

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->handle($input, $output);
        } catch (ValidationException $e) {
            foreach ($e->errors as $field => $error) {
                $output->writeln(sprintf('<error>%s: %s</error>', $field, $this->translator->translate($error, [], 'en')));
            }

            return Command::INVALID;
        }
    }

    protected function stringArgument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    protected function roles(InputInterface $input): array
    {
        $roles = $input->getOption('role');
        $list = [];
        foreach (is_array($roles) ? $roles : [] as $role) {
            if (is_string($role)) {
                foreach (explode(',', $role) as $part) {
                    if (trim($part) !== '') {
                        $list[] = trim($part);
                    }
                }
            }
        }

        return $list;
    }
}
