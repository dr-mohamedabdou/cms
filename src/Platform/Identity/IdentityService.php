<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Foundation\Version;
use Cms\Security\Crypto\Encrypter;
use Psr\Clock\ClockInterface;

/**
 * Creates and uses the installation identity. The Ed25519 private key is stored
 * encrypted with the app key and is decrypted only for the duration of a signature.
 */
final readonly class IdentityService
{
    public const string PERMISSION = 'system.identity.manage';

    public function __construct(
        private IdentityRepository $repository,
        private Encrypter $encrypter,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private AuthorizerInterface $authorizer,
    ) {}

    public function create(string $baseUrl, string $databaseName, string $environment, string $schemaVersion): InstallationIdentity
    {
        $this->authorizer->authorize(self::PERMISSION);
        if ($this->repository->exists()) {
            throw new \LogicException('This installation already has an identity.');
        }

        $uuid = $this->ids->uuid();
        $keyPair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $identity = new InstallationIdentity(
            $uuid,
            sodium_crypto_sign_publickey($keyPair),
            Fingerprint::compute($uuid, $baseUrl, $databaseName),
            Version::CORE,
            $schemaVersion,
            $environment,
            $this->clock->now(),
        );
        try {
            $this->repository->insert($identity, $this->encrypter->encrypt($secretKey));
        } finally {
            sodium_memzero($secretKey);
            sodium_memzero($keyPair);
        }

        return $identity;
    }

    public function find(): ?InstallationIdentity
    {
        return $this->repository->find();
    }

    public function current(): InstallationIdentity
    {
        return $this->repository->find() ?? throw new \RuntimeException('This installation has no identity. Run the installer.');
    }

    /** Detached Ed25519 signature made with the installation key. */
    public function sign(string $message): string
    {
        $secretKey = $this->encrypter->decrypt($this->repository->encryptedPrivateKey());
        if ($secretKey === '') {
            throw new \RuntimeException('The installation private key is empty.');
        }
        try {
            return sodium_crypto_sign_detached($message, $secretKey);
        } finally {
            sodium_memzero($secretKey);
        }
    }

    public function verify(string $message, string $signature): bool
    {
        $publicKey = $this->current()->publicKey;

        return $publicKey !== '' && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
    }

    public function cloneStatus(string $baseUrl, string $databaseName): CloneStatus
    {
        $identity = $this->current();

        return hash_equals($identity->fingerprint, Fingerprint::compute($identity->uuid, $baseUrl, $databaseName))
            ? CloneStatus::Original
            : CloneStatus::PossibleClone;
    }

    /**
     * Re-encrypts the private key with the current app key (after key rotation).
     * Returns false when it was already encrypted with the current key.
     */
    public function reencryptPrivateKey(): bool
    {
        $this->authorizer->authorize(self::PERMISSION);
        $encrypted = $this->repository->encryptedPrivateKey();
        if (!$this->encrypter->needsReencryption($encrypted)) {
            return false;
        }
        $secretKey = $this->encrypter->decrypt($encrypted);
        try {
            $this->repository->update(['private_key_enc' => $this->encrypter->encrypt($secretKey), 'updated_at' => $this->clock->now()]);
        } finally {
            sodium_memzero($secretKey);
        }

        return true;
    }

    public function recordVersions(string $schemaVersion): void
    {
        $this->authorizer->authorize(self::PERMISSION);
        $this->repository->update(['core_version' => Version::CORE, 'schema_version' => $schemaVersion, 'updated_at' => $this->clock->now()]);
    }
}
