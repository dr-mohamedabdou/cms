<?php

declare(strict_types=1);

namespace Cms\Sdk\Command;

use Cms\Foundation\Application;
use Cms\Sdk\ThemeScaffolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'make:theme', description: 'Create a theme in extensions/themes: a child of another theme, or a standalone copy (development only)')]
final class MakeThemeCommand extends ScaffoldCommand
{
    public function __construct(Application $app, private readonly ThemeScaffolder $scaffolder)
    {
        parent::__construct($app);
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'The theme\'s slug, such as acme-corporate');
        $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'Its name in English');
        $this->addOption('name-ar', null, InputOption::VALUE_REQUIRED, 'Its name in Arabic (the English name when left out)');
        $this->addOption('parent', null, InputOption::VALUE_REQUIRED, 'The theme to start from', 'default');
        $this->addOption('standalone', null, InputOption::VALUE_NONE, 'Copy the theme instead of making a child of it');
        $this->addOption('author', null, InputOption::VALUE_REQUIRED, 'The author\'s name');
    }

    protected function generate(InputInterface $input): array
    {
        $slug = self::argument($input, 'slug');
        $name = self::option($input, 'name');
        $parent = self::option($input, 'parent');
        $standalone = $input->getOption('standalone') === true;
        $result = $this->scaffolder->create($slug, $name !== '' ? $name : ucwords(str_replace('-', ' ', $slug)), self::option($input, 'name-ar'), $parent !== '' ? $parent : 'default', $standalone, self::option($input, 'author'));

        return [
            sprintf('Created the theme %s (%s of %s):', $slug, $standalone ? 'a standalone copy' : 'a child', $parent !== '' ? $parent : 'default'),
            ...self::listing('extensions/themes/' . $slug, $result['files']),
            sprintf('It is derived from %s, so it keeps its licence: %s.', $parent !== '' ? $parent : 'default', $result['license']),
            'Activate it under Appearance → Themes.',
        ];
    }
}
