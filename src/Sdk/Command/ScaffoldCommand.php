<?php

declare(strict_types=1);

namespace Cms\Sdk\Command;

use Cms\Foundation\Application;
use Cms\Foundation\Environment;
use Cms\Sdk\ScaffoldException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared shape of the make:* commands (ADR-037): they run only when app.env
 * is development or testing, and print what they wrote or why they refused.
 *
 * @internal
 */
abstract class ScaffoldCommand extends Command
{
    public function __construct(private readonly Application $app)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $environment = $this->app->environment();
        if (!in_array($environment, [Environment::Development, Environment::Testing], true)) {
            $output->writeln(sprintf('<error>%s generates code, so it runs only when app.env is development or testing (it is %s).</error>', $this->getName() ?? 'make', $environment->value));

            return Command::FAILURE;
        }
        try {
            foreach ($this->generate($input) as $line) {
                $output->writeln($line);
            }
        } catch (ScaffoldException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Writes the files and returns the lines to print.
     *
     * @return list<string>
     *
     * @throws ScaffoldException
     */
    abstract protected function generate(InputInterface $input): array;

    protected static function argument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return is_string($value) ? trim($value) : '';
    }

    protected static function option(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    protected static function listing(string $root, array $files): array
    {
        return array_map(static fn(string $file): string => '  <info>' . $root . '/' . $file . '</info>', $files);
    }
}
