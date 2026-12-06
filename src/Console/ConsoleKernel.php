<?php

declare(strict_types=1);

namespace Cms\Console;

use Cms\Foundation\Application;
use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Foundation\Version;
use Symfony\Component\Console\Application as SymfonyConsole;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Entry point for bin/cms. Commands are contributed by providers and resolved
 * from the container.
 */
final class ConsoleKernel
{
    public function __construct(
        private readonly Application $app,
        private readonly RequestContext $context,
        private readonly IdGenerator $ids,
    ) {}

    public function console(): SymfonyConsole
    {
        $console = new SymfonyConsole('CMS', Version::CORE);
        $console->setAutoExit(false);

        foreach ($this->app->providersImplementing(CommandProviderInterface::class) as $provider) {
            foreach ($provider->commands() as $class) {
                $console->addCommand($this->app->make($class));
            }
        }

        return $console;
    }

    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        $this->context->setRequestId($this->ids->ulid());

        return $this->console()->run($input, $output);
    }

    /**
     * @param class-string<Command> $class
     */
    public function command(string $class): Command
    {
        return $this->app->make($class);
    }
}
