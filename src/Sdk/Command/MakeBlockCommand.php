<?php

declare(strict_types=1);

namespace Cms\Sdk\Command;

use Cms\Foundation\Application;
use Cms\Sdk\BlockScaffolder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand(name: 'make:block', description: 'Add a block type to a plugin: its class, template and labels (development only)')]
final class MakeBlockCommand extends ScaffoldCommand
{
    public function __construct(Application $app, private readonly BlockScaffolder $scaffolder)
    {
        parent::__construct($app);
    }

    protected function configure(): void
    {
        $this->addArgument('plugin', InputArgument::REQUIRED, 'The plugin\'s slug');
        $this->addArgument('name', InputArgument::REQUIRED, 'The block\'s name, such as event_card');
        $this->addOption('label', null, InputOption::VALUE_REQUIRED, 'Its label in English');
        $this->addOption('label-ar', null, InputOption::VALUE_REQUIRED, 'Its label in Arabic (the English label when left out)');
    }

    protected function generate(InputInterface $input): array
    {
        $plugin = self::argument($input, 'plugin');
        $result = $this->scaffolder->create($plugin, self::argument($input, 'name'), self::option($input, 'label'), self::option($input, 'label-ar'));

        $lines = ['Added the block ' . $result['name'] . ':', ...self::listing('extensions/plugins/' . $plugin, $result['files'])];
        if (!$result['registered']) {
            $lines[] = 'Register it in the plugin\'s register(): ' . $result['register'];
        }
        if ($result['capability_added']) {
            $lines[] = 'The plugin now requests the blocks capability: if it is active, deactivate and activate it again (or raise its version and run plugin:upgrade) so the capability is granted.';
        }
        if (self::option($input, 'label-ar') === '') {
            $lines[] = 'Translate the block\'s label in lang/ar.json: it is in English for now.';
        }

        return $lines;
    }
}
