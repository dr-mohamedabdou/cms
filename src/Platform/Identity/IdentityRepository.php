<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

use Cms\Database\Connection;
use Cms\Database\DatabaseException;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Storage for {prefix}system_identity (single row, id = 1).
 *
 * @internal
 */
final readonly class IdentityRepository
{
    public const string TABLE = 'system_identity';

    public function __construct(private Connection $connection) {}

    /**
     * True when an identity row exists. False when the table does not exist yet.
     */
    public function exists(): bool
    {
        try {
            return $this->connection->table(self::TABLE)->where('id', 1)->exists();
        } catch (\PDOException|DatabaseException $e) {
            if (self::isMissingTable($e)) {
                return false;
            }

            throw $e;
        }
    }

    public function find(): ?InstallationIdentity
    {
        $row = $this->connection->table(self::TABLE)->where('id', 1)->first();
        if ($row === null) {
            return null;
        }

        return new InstallationIdentity(
            IdGenerator::bytesToUuid(Row::string($row, 'installation_uuid')),
            Row::string($row, 'public_key'),
            Row::string($row, 'fingerprint'),
            Row::string($row, 'core_version'),
            Row::string($row, 'schema_version'),
            Row::string($row, 'environment'),
            new \DateTimeImmutable(Row::string($row, 'installed_at'), new \DateTimeZone('UTC')),
        );
    }

    public function encryptedPrivateKey(): string
    {
        $value = $this->connection->table(self::TABLE)->where('id', 1)->value('private_key_enc');

        return is_string($value) ? $value : throw new \RuntimeException('No installation identity exists.');
    }

    public function insert(InstallationIdentity $identity, string $encryptedPrivateKey): void
    {
        $this->connection->table(self::TABLE)->insert([
            'id' => 1,
            'installation_uuid' => IdGenerator::uuidToBytes($identity->uuid),
            'core_version' => $identity->coreVersion,
            'schema_version' => $identity->schemaVersion,
            'public_key' => $identity->publicKey,
            'private_key_enc' => $encryptedPrivateKey,
            'fingerprint' => $identity->fingerprint,
            'environment' => $identity->environment,
            'installed_at' => $identity->installedAt,
            'updated_at' => $identity->installedAt,
        ]);
    }

    /**
     * @param array<string, string|\DateTimeImmutable> $values
     */
    public function update(array $values): void
    {
        $this->connection->table(self::TABLE)->where('id', 1)->update($values);
    }

    private static function isMissingTable(\Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            // SQLSTATE 42S02: base table or view not found.
            if ($current instanceof \PDOException && $current->getCode() === '42S02') {
                return true;
            }
        }

        return false;
    }
}
