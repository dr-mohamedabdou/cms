<?php

declare(strict_types=1);

namespace Cms\Console\Command;

use Cms\Http\Routing\Router;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'route:list', description: 'List HTTP routes with the permission each requires')]
final class RouteListCommand extends Command
{
    public function __construct(private readonly Router $router)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        foreach ($this->router->routes() as $route) {
            $rows[] = [implode('|', $route->methods), $route->path, $route->name ?? '', $route->permission, $route->handlerDescription()];
        }
        (new SymfonyStyle($input, $output))->table(['Method', 'Path', 'Name', 'Permission', 'Handler'], $rows);

        return self::SUCCESS;
    }
}
