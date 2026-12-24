<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

use Cms\Extension\Marketplace\RegistryCatalogue;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;

/**
 * Ed25519 public keys trusted to sign packages: the bundled list
 * (resources/security/trusted-keys.json) plus security.extensions.trusted_keys
 * (both map a key id to a base64-encoded 32-byte public key), then the
 * vendor keys the configured registries vouch for (ADR-044), which never
 * replace a key id set here. A key id any registry revokes is not trusted,
 * wherever it is listed.
 *
 * @internal
 */
final readonly class TrustedKeys
{
    private const string KEY_ID = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,95}$/D';

    public function __construct(private Paths $paths, private Config $config, private RegistryCatalogue $registries) {}

    /**
     * @return array<string, string> key id => raw public key
     */
    public function all(): array
    {
        $keys = $this->configured();

        return array_diff_key($this->candidates($keys), $this->revoked());
    }

    /**
     * The bundled and configured keys.
     *
     * @return array<string, string> key id => raw public key
     */
    private function configured(): array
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

    /**
     * Key ids whose key, as this site would trust it, a registry revoked
     * (ADR-044), with the reason. A registry revokes a key it listed; a key
     * configured here is affected only when it is the same key.
     *
     * @return array<string, string>
     */
    public function revoked(): array
    {
        $revoked = [];
        foreach ($this->candidates($this->configured()) as $keyId => $publicKey) {
            $reason = $this->registries->revocation($keyId, $publicKey);
            if ($reason !== null) {
                $revoked[$keyId] = $reason;
            }
        }

        return $revoked;
    }

    /**
     * @param array<string, string> $configured
     *
     * @return array<string, string>
     */
    private function candidates(array $configured): array
    {
        return $configured + $this->registries->vendorKeys();
    }
}
