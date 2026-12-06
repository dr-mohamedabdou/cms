<?php

declare(strict_types=1);

namespace Cms\Audit\Command;

use Cms\Audit\AuditVerifier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'audit:verify', description: 'Verify the audit log hash chain')]
final class AuditVerifyCommand extends Command
{
    public function __construct(private readonly AuditVerifier $verifier)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->verifier->verify();
        if (!$result['valid']) {
            $output->writeln(sprintf('<error>Audit chain broken at entry %s: %s.</error>', $result['broken_at'], $result['reason']));
            $output->writeln(sprintf('%d entries verified before the break.', $result['entries']));

            return Command::FAILURE;
        }
        $output->writeln(sprintf('<info>Audit chain valid: %d entries.</info>', $result['entries']));
        // Record this externally (e.g. in a ticket or a monitoring system): it detects removal of the newest entries.
        $output->writeln('Head hash: ' . $result['head']);

        return Command::SUCCESS;
    }
}
