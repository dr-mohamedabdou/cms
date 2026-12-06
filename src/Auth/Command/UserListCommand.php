<?php

declare(strict_types=1);

namespace Cms\Auth\Command;

use Cms\Auth\User\UserService;
use Cms\Contracts\I18n\TranslatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'user:list', description: 'List users, their roles and status')]
final class UserListCommand extends UserCommand
{
    public function __construct(TranslatorInterface $translator, private readonly UserService $users)
    {
        parent::__construct($translator);
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $table = new Table($output);
        $table->setHeaders(['UUID', 'Email', 'Name', 'Status', 'Roles', '2FA', 'Locked until', 'Last sign-in']);
        foreach ($this->users->list() as ['user' => $user, 'roles' => $roles]) {
            $table->addRow([
                $user->uuid,
                $user->email,
                $user->displayName,
                $user->status->value,
                implode(', ', $roles),
                $user->hasTwoFactor() ? 'yes' : 'no',
                $user->lockedUntil?->format('Y-m-d H:i') ?? '',
                $user->lastLoginAt?->format('Y-m-d H:i') ?? '',
            ]);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
