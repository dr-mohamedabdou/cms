<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Install\ConfigWriter;
use Cms\Platform\Identity\IdentityRepository;
use Cms\Platform\Identity\IdentityService;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use Psr\Clock\ClockInterface;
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
        private readonly IdentityRepository $identities,
        private readonly IdGenerator $ids,
        private readonly ClockInterface $clock,
        private readonly AuthorizerInterface $authorizer,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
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

        $service = new IdentityService($this->identities, new Encrypter(new Keyring($new, $old)), $this->ids, $this->clock, $this->authorizer);
        $reencrypted = $this->identities->exists() && $service->reencryptPrivateKey();

        $output->writeln('<info>The application key was rotated.</info>');
        $output->writeln($reencrypted ? 'The installation private key was re-encrypted with the new key.' : 'No stored secrets needed re-encryption.');
        $output->writeln(sprintf('Previous keys kept for decryption: %d (oldest dropped beyond %d).', count($app['previous_keys']), self::KEEP_PREVIOUS));

        return Command::SUCCESS;
    }
}
