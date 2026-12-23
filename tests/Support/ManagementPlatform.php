<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Management\Signature\SignatureProfile;
use Cms\Testing\TestClient;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A stand-in for a central management platform in tests: its own Ed25519
 * key pair, and signed requests built the way API_DOCUMENTATION.md §4.1
 * describes. Every part of a request can be overridden to build the
 * refusals the verification tests need.
 */
final class ManagementPlatform
{
    public readonly string $secretKey;
    public readonly string $publicKey;

    public function __construct(public readonly string $platformId = 'acme', public readonly string $name = 'Acme Central')
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
    }

    public function keyId(): string
    {
        return 'platform:' . $this->platformId;
    }

    /**
     * @return array<string, string>
     */
    public function pairingBody(string $code): array
    {
        return [
            'code' => $code,
            'platform_id' => $this->platformId,
            'platform_name' => $this->name,
            'platform_public_key' => base64_encode($this->publicKey),
            'base_url' => 'https://central.example.test',
        ];
    }

    /**
     * A signed request. $o overrides: method_signed, uri_signed (the target URI
     * that is signed), created, keyid, alg, nonce, nonce_signed, digest,
     * digest_signed, installation, installation_signed, components, secret,
     * signature_input, signature, label, omit (list of header names).
     *
     * @param array<string, mixed> $o
     */
    public function sign(TestClient $client, string $method, string $path, string $installation, int $now, string $body = '', array $o = []): ServerRequestInterface
    {
        $string = static fn(string $key, string $default): string => is_string($o[$key] ?? null) ? $o[$key] : $default;
        $nonce = $string('nonce', SignatureProfile::nonce());
        $digest = $string('digest', SignatureProfile::digest($body));
        $installationHeader = $string('installation', $installation);
        $components = is_array($o['components'] ?? null) ? array_values(array_filter($o['components'], 'is_string')) : SignatureProfile::REQUEST_COMPONENTS;
        $created = is_int($o['created'] ?? null) ? $o['created'] : $now;
        $params = '(' . implode(' ', $components) . ');created=' . $created . ';keyid="' . $string('keyid', $this->keyId()) . '";alg="' . $string('alg', 'ed25519') . '"';
        $values = [
            '"@method"' => $string('method_signed', $method),
            '"@target-uri"' => $string('uri_signed', 'http://localhost' . $path),
            '"content-digest"' => $string('digest_signed', $digest),
            '"x-cms-installation"' => $string('installation_signed', $installationHeader),
            '"x-cms-nonce"' => $string('nonce_signed', $nonce),
        ];
        $lines = [];
        foreach ($components as $component) {
            $lines[] = [$component, $values[$component] ?? ''];
        }
        $secret = $string('secret', $this->secretKey);
        $signature = $secret === '' ? str_repeat("\0", 64) : sodium_crypto_sign_detached(SignatureProfile::base($lines, $params), $secret);
        $label = $string('label', 'sig1');

        $request = $client->request($method, $path)->withHeader('Accept', 'application/json');
        $headers = [
            'Content-Digest' => $digest,
            'X-CMS-Installation' => $installationHeader,
            'X-CMS-Nonce' => $nonce,
            'Signature-Input' => $string('signature_input', 'sig1=' . $params),
            'Signature' => $string('signature', $label . '=:' . base64_encode($signature) . ':'),
        ];
        $omit = is_array($o['omit'] ?? null) ? $o['omit'] : [];
        foreach ($headers as $name => $value) {
            if (!in_array($name, $omit, true)) {
                $request = $request->withHeader($name, $value);
            }
        }
        if ($body !== '') {
            $request = $request->withHeader('Content-Type', 'application/json');
        }

        return $request->withBody(Stream::create($body));
    }

    /**
     * Checks a response's signature with the installation key, as a platform
     * would. Returns the covered components, or null when it does not verify.
     *
     * @return list<string>|null
     */
    public static function verifyResponse(ResponseInterface $response, string $installationKey, ?string $requestNonce): ?array
    {
        $input = $response->getHeaderLine('Signature-Input');
        $signature = $response->getHeaderLine('Signature');
        if (preg_match('/^sig1=(\(([^)]*)\)(;.*))$/D', $input, $m) !== 1 || preg_match('/^sig1=:([A-Za-z0-9+\/=]+):$/D', $signature, $s) !== 1) {
            return null;
        }
        $components = $m[2] === '' ? [] : explode(' ', $m[2]);
        $body = (string) $response->getBody();
        if ($response->getHeaderLine('Content-Digest') !== SignatureProfile::digest($body)) {
            return null;
        }
        $values = [
            '"@status"' => (string) $response->getStatusCode(),
            '"content-digest"' => $response->getHeaderLine('Content-Digest'),
            '"x-cms-installation"' => $response->getHeaderLine('X-CMS-Installation'),
            '"x-cms-nonce";req' => $requestNonce ?? '',
        ];
        $lines = [];
        foreach ($components as $component) {
            $lines[] = [$component, $values[$component] ?? ''];
        }
        $bytes = base64_decode($s[1], true);
        if (!is_string($bytes) || strlen($bytes) !== 64 || $installationKey === '') {
            return null;
        }

        return sodium_crypto_sign_verify_detached($bytes, SignatureProfile::base($lines, $m[1]), $installationKey) ? $components : null;
    }
}
