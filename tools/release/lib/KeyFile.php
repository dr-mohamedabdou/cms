<?php

declare(strict_types=1);

namespace Cms\Tools\Release;

/**
 * An Ed25519 signing key on disk: a release key (ADR-031), or a vendor's
 * or registry's key for the marketplace tools (ADR-044). JSON with the key
 * id, the algorithm, the public key and the secret key, base64, mode 0600.
 * Development tooling only; never shipped, and the production key is never
 * committed or given to CI.
 */
final readonly class KeyFile
{
    public const string KEY_ID = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,95}$/D';

    private function __construct(public string $keyId, public string $publicKey, public string $secretKey) {}

    /**
     * Creates a new key pair in $path, which must not exist.
     */
    public static function generate(string $path, string $keyId): self
    {
        if (preg_match(self::KEY_ID, $keyId) !== 1) {
            throw new \InvalidArgumentException('The key id may hold letters, digits and : . _ - (at most 96 characters).');
        }
        if (file_exists($path)) {
            throw new \RuntimeException('Refusing to overwrite ' . $path . '.');
        }
        $pair = sodium_crypto_sign_keypair();
        $key = new self($keyId, sodium_crypto_sign_publickey($pair), sodium_crypto_sign_secretkey($pair));
        $json = json_encode([
            'key_id' => $keyId,
            'algorithm' => 'ed25519',
            'public_key' => base64_encode($key->publicKey),
            'secret_key' => base64_encode($key->secretKey),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        $old = umask(0o077);
        try {
            $handle = @fopen($path, 'x');
            if ($handle === false) {
                throw new \RuntimeException('Cannot create ' . $path . '.');
            }
            fwrite($handle, $json);
            fclose($handle);
        } finally {
            umask($old);
        }
        chmod($path, 0o600);

        return $key;
    }

    public static function read(string $path): self
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['algorithm'] ?? null) !== 'ed25519') {
            throw new \RuntimeException($path . ' is not an Ed25519 key file.');
        }
        $keyId = $data['key_id'] ?? null;
        $public = is_string($data['public_key'] ?? null) ? base64_decode($data['public_key'], true) : false;
        $secret = is_string($data['secret_key'] ?? null) ? base64_decode($data['secret_key'], true) : false;
        if (!is_string($keyId) || preg_match(self::KEY_ID, $keyId) !== 1 || !is_string($public) || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || sodium_crypto_sign_publickey_from_secretkey($secret) !== $public) {
            throw new \RuntimeException($path . ' holds an invalid key.');
        }

        return new self($keyId, $public, $secret);
    }

    /**
     * A detached signature in the format of an update package's manifest.sig.
     */
    public function sign(string $message): string
    {
        if ($this->secretKey === '') {
            throw new \LogicException('No secret key.');
        }

        return json_encode([
            'key_id' => $this->keyId,
            'algorithm' => 'ed25519',
            'signature' => base64_encode(sodium_crypto_sign_detached($message, $this->secretKey)),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** The entry for resources/security/release-keys.json. */
    public function publicEntry(): string
    {
        return json_encode([$this->keyId => base64_encode($this->publicKey)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
