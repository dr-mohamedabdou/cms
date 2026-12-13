<?php

declare(strict_types=1);

namespace Cms\Backup\Command;

use Cms\Backup\BackupException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Shared passphrase handling: passphrases are never accepted as arguments.
 * They come from an environment variable (--passphrase-env) or a hidden prompt.
 *
 * @internal
 */
abstract class BackupCommand extends Command
{
    public const string DEFAULT_ENV = 'CMS_BACKUP_PASSPHRASE';

    protected function addPassphraseOptions(string $flagDescription): static
    {
        return $this
            ->addOption('passphrase', null, InputOption::VALUE_NONE, $flagDescription)
            ->addOption('passphrase-env', null, InputOption::VALUE_REQUIRED, 'Read the passphrase from this environment variable (implies --passphrase)');
    }

    /**
     * @param bool $required ask even without --passphrase (the backup is encrypted)
     *
     * @return string|false|null the passphrase, null when none was asked for, false when it could not be read
     */
    protected function passphrase(InputInterface $input, OutputInterface $output, bool $confirm, bool $required = false): string|false|null
    {
        $env = $input->getOption('passphrase-env');
        if (is_string($env) && $env !== '') {
            $value = getenv($env);
            if (!is_string($value) || $value === '') {
                $output->writeln(sprintf('<error>The environment variable %s is not set.</error>', $env));

                return false;
            }

            return $value;
        }
        if ($input->getOption('passphrase') !== true && !$required) {
            return null;
        }
        if (!$input->isInteractive()) {
            $output->writeln(sprintf('<error>Pass --passphrase-env=%s when running without a terminal. Passphrases are never accepted as arguments.</error>', self::DEFAULT_ENV));

            return false;
        }
        $helper = $this->getHelper('question');
        if (!$helper instanceof QuestionHelper) {
            return false;
        }
        $first = $helper->ask($input, $output, (new Question('Backup passphrase: '))->setHidden(true)->setHiddenFallback(false));
        if (!is_string($first) || $first === '') {
            $output->writeln('<error>No passphrase was given.</error>');

            return false;
        }
        if ($confirm) {
            $second = $helper->ask($input, $output, (new Question('Repeat the passphrase: '))->setHidden(true)->setHiddenFallback(false));
            if (!is_string($second) || !hash_equals($first, $second)) {
                $output->writeln('<error>The passphrases do not match.</error>');

                return false;
            }
        }

        return $first;
    }

    protected function argument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return is_string($value) ? $value : '';
    }

    protected function failed(OutputInterface $output, BackupException $e): int
    {
        $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

        return Command::FAILURE;
    }

    protected static function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return $i === 0 ? $bytes . ' B' : sprintf('%.1f %s', $value, $units[$i]);
    }
}
