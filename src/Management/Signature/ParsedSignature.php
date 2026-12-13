<?php

declare(strict_types=1);

namespace Cms\Management\Signature;

/**
 * A signature taken apart from the Signature-Input and Signature headers.
 *
 * @internal
 */
final readonly class ParsedSignature
{
    /**
     * @param list<string> $components covered component identifiers as sent, quotes included
     * @param string $params the serialized parameters exactly as sent (the "@signature-params" value)
     */
    public function __construct(
        public string $label,
        public array $components,
        public string $params,
        public int $created,
        public string $keyId,
        public string $algorithm,
        public string $signature,
    ) {}
}
