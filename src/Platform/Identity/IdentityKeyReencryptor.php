<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\ReencryptorInterface;
use Psr\Clock\ClockInterface;

final readonly class IdentityKeyReencryptor implements ReencryptorInterface
{
    public function __construct(
        private IdentityRepository $identities,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private AuthorizerInterface $authorizer,
    ) {}

    public function describe(): string
    {
        return 'installation private key';
    }

    public function reencrypt(Encrypter $encrypter): int
    {
        if (!$this->identities->exists()) {
            return 0;
        }

        return (new IdentityService($this->identities, $encrypter, $this->ids, $this->clock, $this->authorizer))->reencryptPrivateKey() ? 1 : 0;
    }
}
