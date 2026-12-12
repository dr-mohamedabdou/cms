<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Platform\Identity\InstallationIdentity;

final readonly class InstallResult
{
    /**
     * @param list<string> $migrations applied core migrations
     */
    public function __construct(public InstallationIdentity $identity, public array $migrations, public string $adminEmail = '', public string $adminUuid = '', public string $starterPack = '') {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'installation_uuid' => $this->identity->uuid,
            'public_key' => $this->identity->publicKeyBase64(),
            'public_key_fingerprint' => $this->identity->publicKeyFingerprint(),
            'core_version' => $this->identity->coreVersion,
            'schema_version' => $this->identity->schemaVersion,
            'environment' => $this->identity->environment,
            'installed_at' => $this->identity->installedAt->format(DATE_ATOM),
            'administrator' => ['email' => $this->adminEmail, 'uuid' => $this->adminUuid],
            'starter_pack' => $this->starterPack === '' ? null : $this->starterPack,
        ];
    }
}
