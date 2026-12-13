<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\ReencryptorInterface;

/**
 * @internal
 */
final readonly class BackupPassphraseReencryptor implements ReencryptorInterface
{
    public function __construct(private BackupSettings $settings) {}

    public function describe(): string
    {
        return 'scheduled backup passphrase';
    }

    public function reencrypt(Encrypter $encrypter): int
    {
        return $this->settings->reencrypt($encrypter);
    }
}
