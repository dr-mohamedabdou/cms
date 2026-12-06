<?php

declare(strict_types=1);

namespace Cms\Platform\License;

use Cms\Contracts\Platform\LicenseProviderInterface;
use Cms\Contracts\Platform\LicenseState;
use Cms\Contracts\Platform\LicenseStatus;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Platform\Identity\IdentityRepository;
use Psr\Clock\ClockInterface;

/**
 * Offline license verification (SECURITY.md §11, ADR-016). No license server.
 *
 * config/license.json:
 *   {"payload": "<base64 JSON>", "signature": "<base64 Ed25519 signature of the decoded payload bytes>"}
 * Payload JSON:
 *   {"license_id", "edition", "licensee", "features": [...], "valid_until": ISO-8601|null,
 *    "installation_uuid": uuid|null, "domains": [...]|null}
 *
 * The signature must verify against one of license.vendor_public_keys. Without a
 * license file the site runs as the community edition.
 */
final class LocalLicenseProvider implements LicenseProviderInterface
{
    private ?LicenseStatus $status = null;

    public function __construct(
        private readonly Paths $paths,
        private readonly Config $config,
        private readonly IdentityRepository $identities,
        private readonly ClockInterface $clock,
    ) {}

    public function status(): LicenseStatus
    {
        return $this->status ??= $this->evaluate();
    }

    private function evaluate(): LicenseStatus
    {
        $file = $this->paths->config('license.json');
        if (!is_file($file)) {
            return LicenseStatus::community();
        }

        $document = json_decode((string) file_get_contents($file), true);
        $payloadBytes = is_array($document) && is_string($document['payload'] ?? null) ? base64_decode($document['payload'], true) : false;
        $signature = is_array($document) && is_string($document['signature'] ?? null) ? base64_decode($document['signature'], true) : false;
        if ($payloadBytes === false || $signature === false || $signature === '' || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return self::invalid('The license file is malformed.');
        }
        if (!$this->signatureIsTrusted($payloadBytes, $signature)) {
            return self::invalid('The license signature is not from a trusted vendor key.');
        }

        $payload = json_decode($payloadBytes, true);
        if (!is_array($payload) || !is_string($payload['license_id'] ?? null) || !is_string($payload['edition'] ?? null)) {
            return self::invalid('The license payload is malformed.');
        }

        $binding = $this->bindingError($payload);
        if ($binding !== null) {
            return self::invalid($binding);
        }

        $validUntil = null;
        if (is_string($payload['valid_until'] ?? null)) {
            try {
                $validUntil = new \DateTimeImmutable($payload['valid_until']);
            } catch (\Exception) {
                return self::invalid('The license expiry date is malformed.');
            }
        }
        $features = is_array($payload['features'] ?? null) ? array_values(array_filter($payload['features'], is_string(...))) : [];
        $expired = $validUntil !== null && $validUntil < $this->clock->now();

        return new LicenseStatus(
            $expired ? LicenseState::Expired : LicenseState::Valid,
            $payload['edition'],
            $payload['license_id'],
            is_string($payload['licensee'] ?? null) ? $payload['licensee'] : null,
            $features,
            $validUntil,
            $expired ? 'The license has expired. The site keeps working; licensed extras are disabled.' : null,
        );
    }

    /**
     * @param non-empty-string $signature
     */
    private function signatureIsTrusted(string $payload, string $signature): bool
    {
        foreach ($this->config->stringList('license.vendor_public_keys') as $encoded) {
            $key = base64_decode($encoded, true);
            if ($key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($signature, $payload, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $payload
     */
    private function bindingError(array $payload): ?string
    {
        $uuid = $payload['installation_uuid'] ?? null;
        if (is_string($uuid)) {
            $identity = $this->identities->find();
            if ($identity === null || strcasecmp($identity->uuid, $uuid) !== 0) {
                return 'The license is bound to a different installation.';
            }
        }

        $domains = $payload['domains'] ?? null;
        if (is_array($domains) && $domains !== []) {
            $host = strtolower((string) parse_url($this->config->string('app.url'), PHP_URL_HOST));
            $allowed = array_map(static fn(mixed $d): string => is_string($d) ? strtolower($d) : '', $domains);
            if (!in_array($host, $allowed, true)) {
                return 'The license is bound to a different domain.';
            }
        }

        return null;
    }

    private static function invalid(string $reason): LicenseStatus
    {
        return new LicenseStatus(LicenseState::Invalid, reason: $reason . ' Running as the community edition.');
    }
}
