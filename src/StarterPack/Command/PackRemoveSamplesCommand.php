<?php

declare(strict_types=1);

namespace Cms\StarterPack\Command;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\ExtensionException;
use Cms\StarterPack\StarterPackService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pack:remove-samples', description: "Move a starter pack's sample content to the trash")]
final class PackRemoveSamplesCommand extends Command
{
    public function __construct(private readonly StarterPackService $packs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::REQUIRED, 'The pack slug');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = $input->getArgument('slug');
        if (!is_string($slug)) {
            return Command::INVALID;
        }
        try {
            $count = $this->packs->removeSamples($slug);
        } catch (ExtensionException | AuthorizationException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('<info>%d sample item(s) moved to the trash.</info>', $count));

        return Command::SUCCESS;
    }
}
