<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Database\Connection;
use Cms\Foundation\Application;
use Cms\Foundation\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'about', description: 'Show version, environment, paths and database status')]
final class AboutCommand extends Command
{
    public function __construct(
        private readonly Application $app,
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $paths = $this->app->paths;

        $io->section('Application');
        $io->definitionList(
            ['Version' => Version::CORE],
            ['Environment' => $this->app->environment()->value],
            ['Debug' => $this->app->isDebug() ? 'on' : 'off'],
            ['Installed' => $this->app->isInstalled() ? 'yes' : 'no'],
            ['PHP' => PHP_VERSION],
        );

        $io->section('Paths');
        $io->definitionList(
            ['Code root' => $paths->codeRoot],
            ['Site root' => $paths->siteRoot],
            ['Public path' => $paths->publicPath],
            ['Storage' => $paths->storage()],
        );

        $io->section('Database');
        $config = $this->connection->config();
        if (!$config->isConfigured()) {
            $io->text('Not configured.');

            return self::SUCCESS;
        }
        $rows = [];
        foreach ($config->describe() as $key => $value) {
            $rows[] = [ucfirst($key) => (string) ($value ?? '-')];
        }
        $io->definitionList(...$rows);
        try {
            $io->text('Server: ' . $this->connection->serverVersion());
        } catch (\Throwable $e) {
            $io->warning($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
