<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;

/**
 * Ed25519 public keys trusted to sign core update packages (ADR-030): the
 * bundled resources/security/release-keys.json plus
 * security.updates.trusted_keys, minus resources/security/revoked-keys.json
 * (key ids or base64 public keys).
 *
 * @internal
 */
final readonly class ReleaseKeys
{
    private const string KEY_ID = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,95}$/D';

    public function __construct(private Paths $paths, private Config $config) {}

    /**
     * @return array<string, string> key id => raw public key
     */
    public function trusted(): array
    {
        $revoked = $this->revoked();
        $keys = [];
        foreach ([$this->file('release-keys.json', 'keys'), $this->configured()] as $list) {
            foreach ($list as $id => $encoded) {
                if (!is_string($encoded) || preg_match(self::KEY_ID, (string) $id) !== 1 || in_array((string) $id, $revoked, true) || in_array($encoded, $revoked, true)) {
                    continue;
                }
                $raw = base64_decode($encoded, true);
                if (is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                    $keys[(string) $id] = $raw;
                }
            }
        }

        return $keys;
    }

    public function isRevoked(string $keyId): bool
    {
        return in_array($keyId, $this->revoked(), true);
    }

    /**
     * @return list<string>
     */
    private function revoked(): array
    {
        $list = [];
        foreach ($this->file('revoked-keys.json', 'revoked') as $value) {
            if (is_string($value)) {
                $list[] = $value;
            }
        }

        return $list;
    }

    /**
     * @return array<mixed>
     */
    private function configured(): array
    {
        $value = $this->config->get('security.updates.trusted_keys', []);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<mixed>
     */
    private function file(string $name, string $key): array
    {
        $path = $this->paths->resources('security/' . $name);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $list = is_array($data) ? $data[$key] ?? [] : [];

        return is_array($list) ? $list : [];
    }
}
