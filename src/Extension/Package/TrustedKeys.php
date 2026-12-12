<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;

/**
 * Ed25519 public keys trusted to sign packages: the bundled list
 * (resources/security/trusted-keys.json) plus security.extensions.trusted_keys.
 * Both map a key id to a base64-encoded 32-byte public key.
 *
 * @internal
 */
final readonly class TrustedKeys
{
    private const string KEY_ID = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,95}$/D';

    public function __construct(private Paths $paths, private Config $config) {}

    /**
     * @return array<string, string> key id => raw public key
     */
    public function all(): array
    {
        $keys = [];
        $file = $this->paths->resources('security/trusted-keys.json');
        $bundled = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $configured = $this->config->get('security.extensions.trusted_keys', []);
        foreach ([is_array($bundled) ? ($bundled['keys'] ?? []) : [], is_array($configured) ? $configured : []] as $list) {
            foreach (is_array($list) ? $list : [] as $id => $encoded) {
                if (!is_string($encoded) || preg_match(self::KEY_ID, (string) $id) !== 1) {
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
}
