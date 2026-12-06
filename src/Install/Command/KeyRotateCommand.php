<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Application;
use Cms\Install\ConfigWriter;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use Cms\Security\Crypto\ReencryptorInterface;
use Cms\Security\Crypto\ReencryptorProviderInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rotates the application key (SECURITY.md §3). The old key stays in
 * app.previous_keys for decryption, so the config is written FIRST: if
 * re-encryption then fails, every value can still be decrypted.
 */
#[AsCommand(name: 'key:rotate', description: 'Generate a new application key and re-encrypt stored secrets')]
final class KeyRotateCommand extends Command
{
    private const int KEEP_PREVIOUS = 3;

    public function __construct(
        private readonly ConfigWriter $writer,
        private readonly Application $app,
        private readonly AuthorizerInterface $authorizer,
        private readonly AuditLoggerInterface $audit,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->authorizer->authorize('system.identity.manage');
        $config = $this->writer->read();
        $app = is_array($config['app'] ?? null) ? $config['app'] : [];
        $current = is_string($app['key'] ?? null) ? $app['key'] : '';
        if ($current === '') {
            $output->writeln('<error>No application key is configured. Install the CMS first.</error>');

            return Command::FAILURE;
        }
        $previous = array_values(array_filter(is_array($app['previous_keys'] ?? null) ? $app['previous_keys'] : [], is_string(...)));
        $old = [AppKey::fromString($current), ...array_map(AppKey::fromString(...), $previous)];

        $new = AppKey::generate();
        $app['key'] = $new->toString();
        $app['previous_keys'] = array_slice([$current, ...$previous], 0, self::KEEP_PREVIOUS);
        $config['app'] = $app;
        $this->writer->write($config);

        $output->writeln('<info>The application key was rotated.</info>');
        $encrypter = new Encrypter(new Keyring($new, $old));
        $report = [];
        foreach ($this->app->providersImplementing(ReencryptorProviderInterface::class) as $provider) {
            foreach ($provider->reencryptors() as $class) {
                $reencryptor = $this->app->make($class);
                if (!$reencryptor instanceof ReencryptorInterface) {
                    throw new \LogicException(sprintf('%s is not a re-encryptor.', $class));
                }
                $count = $reencryptor->reencrypt($encrypter);
                $report[$reencryptor->describe()] = $count;
                $output->writeln(sprintf('Re-encrypted %s: %d.', $reencryptor->describe(), $count));
            }
        }
        $this->audit->record('system.key_rotated', null, null, ['reencrypted' => $report, 'previous_keys_kept' => count($app['previous_keys'])]);
        $output->writeln(sprintf('Previous keys kept for decryption: %d (oldest dropped beyond %d).', count($app['previous_keys']), self::KEEP_PREVIOUS));

        return Command::SUCCESS;
    }
}
