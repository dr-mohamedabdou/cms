<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Rbac\CorePermissions;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\ReencryptorInterface;

/**
 * Re-encrypts users.two_factor_secret_enc and users.two_factor_recovery_enc
 * after a key rotation.
 */
final readonly class TwoFactorReencryptor implements ReencryptorInterface
{
    private const array COLUMNS = ['two_factor_secret_enc', 'two_factor_recovery_enc'];

    public function __construct(private Connection $db, private AuthorizerInterface $authorizer) {}

    public function describe(): string
    {
        return 'two-factor secrets and recovery codes';
    }

    public function reencrypt(Encrypter $encrypter): int
    {
        $this->authorizer->authorize(CorePermissions::IDENTITY_MANAGE);
        $count = 0;
        $rows = $this->db->table('users')->select('id', ...self::COLUMNS)->whereNotNull('two_factor_secret_enc')->get();
        foreach ($rows as $row) {
            $values = [];
            foreach (self::COLUMNS as $column) {
                $value = $row[$column] ?? null;
                if ($value !== null && $encrypter->needsReencryption(Row::string($row, $column))) {
                    $values[$column] = $encrypter->encrypt($encrypter->decrypt(Row::string($row, $column)));
                }
            }
            if ($values !== []) {
                $this->db->table('users')->where('id', Row::int($row, 'id'))->update($values);
                $count += count($values);
            }
        }

        return $count;
    }
}
