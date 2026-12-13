<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

/**
 * Reads one signature from the Signature-Input and Signature headers
 * (RFC 9421 §4, structured fields of RFC 8941), strictly: one signature
 * only, string components only, and the parameters created, keyid and alg,
 * each once. Anything else is refused rather than guessed at.
 *
 * @internal
 */
final class SignatureParser
{
    private const string LABEL = '[a-z][a-z0-9_.-]{0,63}';

    private function __construct() {}

    /**
     * @throws VerificationFailure
     */
    public static function parse(string $input, string $signature): ParsedSignature
    {
        if (preg_match('/^(' . self::LABEL . ')=(\(((?:"[^"\\\\\x00-\x1f\x7f]*"(?: "[^"\\\\\x00-\x1f\x7f]*")*)?)\)((?:;[a-z][a-z0-9_.-]{0,63}=(?:[0-9]{1,15}|"[\x20\x21\x23-\x5b\x5d-\x7e]{0,128}"))*))$/D', $input, $m) !== 1) {
            throw new VerificationFailure('signature_input_malformed');
        }
        [, $label, $params, $inner, $parameters] = $m;
        $components = $inner === '' ? [] : explode(' ', $inner);

        $values = [];
        preg_match_all('/;([a-z][a-z0-9_.-]{0,63})=([0-9]{1,15}|"[^"]*")/', $parameters, $pairs, PREG_SET_ORDER);
        foreach ($pairs as [, $name, $value]) {
            if (isset($values[$name]) || !in_array($name, ['created', 'keyid', 'alg'], true)) {
                throw new VerificationFailure('signature_params_invalid');
            }
            $values[$name] = $value;
        }
        $created = $values['created'] ?? '';
        $keyId = $values['keyid'] ?? '';
        $alg = $values['alg'] ?? '';
        if (preg_match('/^[0-9]{1,15}$/D', $created) !== 1 || !str_starts_with($keyId, '"') || !str_starts_with($alg, '"')) {
            throw new VerificationFailure('signature_params_invalid');
        }

        if (preg_match('/^(' . self::LABEL . ')=:([A-Za-z0-9+\/]{86}==):$/D', $signature, $s) !== 1 || $s[1] !== $label) {
            throw new VerificationFailure('signature_malformed');
        }
        $bytes = base64_decode($s[2], true);
        if (!is_string($bytes) || strlen($bytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new VerificationFailure('signature_malformed');
        }

        return new ParsedSignature($label, $components, $params, (int) $created, substr($keyId, 1, -1), substr($alg, 1, -1), $bytes);
    }
}
