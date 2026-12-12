<?php

declare(strict_types=1);

namespace Cms\StarterPack\Command;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\ExtensionException;
use Cms\StarterPack\StarterPackService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'pack:apply', description: 'Apply a starter pack: content types, pages, menus and settings (once per pack)')]
final class PackApplyCommand extends Command
{
    public function __construct(private readonly StarterPackService $packs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('slug', InputArgument::OPTIONAL, 'The pack slug (its directory in extensions/starter-packs)')
            ->addOption('sample', null, InputOption::VALUE_NONE, 'Also create the sample content (removable later with pack:remove-samples)')
            ->addOption('pending', null, InputOption::VALUE_NONE, 'Apply the pack chosen during installation, if any');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slug = $input->getArgument('slug');
        $sample = $input->getOption('sample') === true;
        if ($input->getOption('pending') === true) {
            $pending = $this->packs->pending();
            if ($pending === null) {
                $output->writeln('No starter pack is waiting to be applied.');

                return Command::SUCCESS;
            }
            $slug = $pending['slug'];
            $sample = $sample || $pending['sample'];
        }
        if (!is_string($slug) || $slug === '') {
            $output->writeln('<error>Give a pack slug, or --pending.</error>');

            return Command::INVALID;
        }
        try {
            $report = $this->packs->apply($slug, $sample);
        } catch (ValidationException $e) {
            $output->writeln('<error>The pack could not be applied; nothing was changed.</error>');
            foreach ($e->errors as $field => $error) {
                $output->writeln(sprintf('  %s: %s', $field, $error));
            }

            return Command::FAILURE;
        } catch (ExtensionException | AuthorizationException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln(sprintf('<info>Starter pack %s applied.</info>', $slug));
        foreach ($report->created as $what => $count) {
            if ($count > 0) {
                $output->writeln(sprintf('  %s: %d', $what, $count));
            }
        }
        foreach ($report->notes as $note) {
            $output->writeln('  note: ' . $note['key'] . ($note['params'] === [] ? '' : ' ' . json_encode($note['params'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        }

        return Command::SUCCESS;
    }
}
