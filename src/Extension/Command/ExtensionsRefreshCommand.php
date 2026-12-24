<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Marketplace\ExtensionUpdates;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[AsCommand(name: 'extensions:refresh', description: 'Fetch and verify the index of each configured extension registry, then list updates and withdrawn versions')]
final class ExtensionsRefreshCommand extends Command
{
    public function __construct(private readonly RegistryService $registries, private readonly ExtensionUpdates $updates)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('registry', InputArgument::OPTIONAL, 'Only this registry');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('registry');
        try {
            $results = $this->registries->refresh(is_string($name) ? $name : null);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        if ($results === []) {
            $output->writeln('No registry is configured (security.extensions.registries).');

            return Command::SUCCESS;
        }
        $failed = false;
        foreach ($results as $registry => $result) {
            if ($result instanceof RegistryIndex) {
                $output->writeln(sprintf('<info>%s: serial %d, built %s, %d packages.</info>', $registry, $result->serial, $result->builtAt->format('Y-m-d H:i'), count($result->packages)));
            } else {
                $failed = true;
                $output->writeln(sprintf('<error>%s: %s</error>', $registry, $result->getMessage()));
            }
        }
        foreach ($this->updates->notices() as $status) {
            $output->writeln(sprintf(
                '<error>%s %s %s: %s</error>',
                $status->type,
                $status->slug,
                $status->version,
                $status->revokedKey !== null ? 'signed by a revoked key (' . $status->revokedKey . ')' : 'withdrawn: ' . ($status->yank()?->text('en') ?? ''),
            ));
        }
        foreach ($this->updates->available() as $status) {
            $output->writeln(sprintf('%s %s: %s → %s (bin/cms extensions:update %s%s)', $status->type, $status->slug, $status->version, $status->update?->version, $status->slug, $status->type === 'theme' ? ' --theme' : ''));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
