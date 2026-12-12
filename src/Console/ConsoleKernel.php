<?php

declare(strict_types=1);

namespace Cms\Console;

use Cms\Contracts\Auth\Actor;
use Cms\Foundation\Application;
use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Foundation\Version;
use Cms\Security\ActorContext;
use Symfony\Component\Console\Application as SymfonyConsole;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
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
        private readonly ActorContext $actors,
    ) {}

    public function console(): SymfonyConsole
    {
        // The console is operated by someone with shell access to the installation.
        $this->actors->set(Actor::system('console'));
        $this->app->boot();
        $console = new SymfonyConsole('CMS', Version::CORE);
        $console->setAutoExit(false);

        foreach ($this->app->providersImplementing(CommandProviderInterface::class) as $provider) {
            foreach ($provider->commands() as $class) {
                $console->addCommand($this->lazy($class));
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
     * Commands are built only when run, so listing commands does not construct
     * services that need configuration (e.g. the app key before installation).
     *
     * @param class-string<Command> $class
     */
    private function lazy(string $class): Command
    {
        $attributes = (new \ReflectionClass($class))->getAttributes(AsCommand::class);
        if ($attributes === []) {
            throw new \LogicException(sprintf('Command %s must declare #[AsCommand].', $class));
        }
        $meta = $attributes[0]->newInstance();
        // AsCommand encodes "hidden" as a leading empty name and aliases as "name|alias".
        $names = explode('|', $meta->name);
        $hidden = $names[0] === '';
        if ($hidden) {
            array_shift($names);
        }
        $name = array_shift($names) ?? '';

        return new LazyCommand($name, $names, $meta->description ?? '', $hidden, fn(): Command => $this->app->make($class));
    }

    /**
     * @param class-string<Command> $class
     */
    public function command(string $class): Command
    {
        $this->actors->set(Actor::system('console'));
        $this->app->boot();

        return $this->app->make($class);
    }
}
