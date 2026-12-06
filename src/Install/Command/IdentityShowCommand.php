<?php

declare(strict_types=1);

namespace Cms\Install\Command;

use Cms\Contracts\Platform\LicenseProviderInterface;
use Cms\Database\DatabaseConfig;
use Cms\Foundation\Config\Config;
use Cms\Http\Response\Responses;
use Cms\Platform\Identity\CloneStatus;
use Cms\Platform\Identity\IdentityService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'identity:show', description: 'Show the installation identity, clone status and license status (JSON)')]
final class IdentityShowCommand extends Command
{
    public function __construct(
        private readonly IdentityService $identities,
        private readonly Config $config,
        private readonly DatabaseConfig $database,
        private readonly LicenseProviderInterface $license,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $identity = $this->identities->find();
        if ($identity === null) {
            $output->writeln('<error>This site has no installation identity.</error>');

            return Command::FAILURE;
        }
        $clone = $this->identities->cloneStatus($this->config->string('app.url'), $this->database->database);
        $license = $this->license->status();

        $output->writeln(json_encode([
            'installation_uuid' => $identity->uuid,
            'public_key' => $identity->publicKeyBase64(),
            'public_key_fingerprint' => $identity->publicKeyFingerprint(),
            'core_version' => $identity->coreVersion,
            'schema_version' => $identity->schemaVersion,
            'environment' => $identity->environment,
            'installed_at' => $identity->installedAt->format(DATE_ATOM),
            'clone_status' => $clone->value,
            'license' => ['state' => $license->state->value, 'edition' => $license->edition, 'reason' => $license->reason],
        ], Responses::JSON_FLAGS | JSON_PRETTY_PRINT));

        if ($clone === CloneStatus::PossibleClone) {
            $output->writeln('<comment>Warning: the base URL or database differs from the one this identity was created for. This copy may be a clone.</comment>');
        }

        return Command::SUCCESS;
    }
}
