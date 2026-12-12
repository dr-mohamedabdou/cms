<?php

declare(strict_types=1);

namespace Cms\Extension\Command;

use Cms\Extension\Integrity\IntegrityChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'integrity:check', description: 'Compare the core and the installed extensions with their recorded checksums')]
final class IntegrityCheckCommand extends Command
{
    public function __construct(private readonly IntegrityChecker $checker)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $problems = 0;
        $core = $this->checker->checkCore();
        if (!$core['manifest']) {
            $output->writeln('<comment>Core: no release manifest (resources/integrity/core.json); a development checkout has none.</comment>');
        } else {
            foreach (['modified' => 'Modified', 'missing' => 'Missing', 'added' => 'Added'] as $key => $label) {
                foreach ($core[$key] as $path) {
                    $output->writeln(sprintf('<error>Core %s: %s</error>', strtolower($label), $path));
                    ++$problems;
                }
            }
            if ($problems === 0) {
                $output->writeln(sprintf('<info>Core %s: all files match.</info>', $core['version'] ?? ''));
            }
        }
        foreach ($this->checker->checkExtensions() as $extension) {
            $line = sprintf('%s %s %s: %s', ucfirst($extension['type']), $extension['slug'], $extension['version'], $extension['status']);
            if (in_array($extension['status'], ['modified', 'missing'], true)) {
                $output->writeln('<error>' . $line . '</error>');
                ++$problems;
            } else {
                $output->writeln($line);
            }
        }

        return $problems === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
