<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

/**
 * The HTTP Message Signatures (RFC 9421) profile of management API v1
 * (API_DOCUMENTATION.md §4.1): which components are covered, the clock
 * window and the header formats.
 *
 * @internal
 */
final class SignatureProfile
{
    /** Components a request signature must cover, in this order. */
    public const array REQUEST_COMPONENTS = ['"@method"', '"@target-uri"', '"content-digest"', '"x-cms-installation"', '"x-cms-nonce"'];

    /** Components of a response signature; the last one only when the request was verified. */
    public const array RESPONSE_COMPONENTS = ['"@status"', '"content-digest"', '"x-cms-installation"'];

    public const string RESPONSE_NONCE_COMPONENT = '"x-cms-nonce";req';

    public const string ALGORITHM = 'ed25519';

    /** Allowed clock difference, in seconds, either way. */
    public const int WINDOW = 300;

    /** The largest request body read for the digest. */
    public const int MAX_BODY = 65536;

    public const string INSTALLATION_HEADER = 'X-CMS-Installation';
    public const string NONCE_HEADER = 'X-CMS-Nonce';

    private function __construct() {}

    /** "sha-256=:…:" for $body. */
    public static function digest(string $body): string
    {
        return 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
    }

    /**
     * The signature base (RFC 9421 §2.5): one line per covered component,
     * then the signature parameters, joined by LF with no final newline.
     *
     * @param list<array{0: string, 1: string}> $lines component identifier and value
     */
    public static function base(array $lines, string $signatureParams): string
    {
        $base = '';
        foreach ($lines as [$component, $value]) {
            if (str_contains($value, "\n") || str_contains($value, "\r")) {
                throw new \InvalidArgumentException('A covered value cannot contain a line break.');
            }
            $base .= $component . ': ' . $value . "\n";
        }

        return $base . '"@signature-params": ' . $signatureParams;
    }

    /**
     * Serialized signature parameters: the inner list of components, then
     * created, keyid and alg.
     *
     * @param list<string> $components
     */
    public static function params(array $components, int $created, string $keyId): string
    {
        if (preg_match('/^[\x20-\x21\x23-\x5b\x5d-\x7e]{1,96}$/D', $keyId) !== 1) {
            throw new \InvalidArgumentException('The key id cannot be serialized.');
        }

        return '(' . implode(' ', $components) . ');created=' . $created . ';keyid="' . $keyId . '";alg="' . self::ALGORITHM . '"';
    }

    /** A fresh nonce: 128 random bits, base64url without padding. */
    public static function nonce(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    /** The 16 bytes of a well-formed nonce, or null. */
    public static function nonceBytes(string $nonce): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{22}$/D', $nonce) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($nonce, '-_', '+/') . '==', true);

        // The last character must not carry bits beyond the 128 (a second spelling of the same nonce).
        return is_string($bytes) && strlen($bytes) === 16 && self::encodeNonce($bytes) === $nonce ? $bytes : null;
    }

    private static function encodeNonce(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
