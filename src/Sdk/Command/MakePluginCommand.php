<?php

declare(strict_types=1);

namespace Cms\Sdk\Command;

use Cms\Foundation\Application;
use Cms\Sdk\PluginScaffolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'make:plugin', description: 'Create a plugin in extensions/plugins: manifest, entry class, admin page, strings and tests (development only)')]
final class MakePluginCommand extends ScaffoldCommand
{
    public function __construct(Application $app, private readonly PluginScaffolder $scaffolder)
    {
        parent::__construct($app);
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'The plugin\'s slug, such as acme-events');
        $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Its name in English');
        $this->addOption('name-ar', null, InputOption::VALUE_REQUIRED, 'Its name in Arabic (the English name when left out)');
        $this->addOption('capabilities', null, InputOption::VALUE_REQUIRED, 'More capabilities to request, comma-separated (such as database,blocks)');
        $this->addOption('author', null, InputOption::VALUE_REQUIRED, 'The author\'s name');
    }

    protected function generate(InputInterface $input): array
    {
        $slug = self::argument($input, 'slug');
        $name = self::option($input, 'name');
        $nameAr = self::option($input, 'name-ar');
        $capabilities = array_values(array_filter(array_map('trim', explode(',', self::option($input, 'capabilities'))), static fn(string $c): bool => $c !== ''));
        $files = $this->scaffolder->create($slug, $name !== '' ? $name : ucwords(str_replace('-', ' ', $slug)), $nameAr, $capabilities, self::option($input, 'author'));

        $lines = ['Created the plugin ' . $slug . ':', ...self::listing('extensions/plugins/' . $slug, $files)];
        if ($nameAr === '') {
            $lines[] = 'Translate the Arabic strings in lang/ar.json and the permission\'s Arabic description in src/Plugin.php: they are in English for now.';
        }
        $lines[] = sprintf('Next: php bin/cms plugin:install %1$s && php bin/cms plugin:activate %1$s', $slug);
        $lines[] = sprintf('Tests: vendor/bin/phpunit -c extensions/plugins/%s/phpunit.xml.dist', $slug);

        return $lines;
    }
}
