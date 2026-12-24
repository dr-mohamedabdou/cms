<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Extension\Marketplace;

use Cms\Extension\Marketplace\IndexParser;
use Cms\Extension\Marketplace\IndexWriter;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryPackage;
use Cms\Extension\Marketplace\RegistryVersion;
use Cms\Extension\Marketplace\VendorKey;
use Cms\Extension\Marketplace\Yank;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * resources/schemas/registry-index.schema.json describes what IndexWriter
 * writes, with the parser's own patterns. Checked with a small validator of
 * the keywords the schema uses (no schema library is a dependency).
 */
#[CoversNothing]
final class IndexSchemaTest extends TestCase
{
    private const string SCHEMA = __DIR__ . '/../../../../resources/schemas/registry-index.schema.json';

    /** @var array<string, mixed> */
    private array $schema;

    protected function setUp(): void
    {
        $schema = json_decode((string) file_get_contents(self::SCHEMA), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);
        $this->schema = [];
        foreach ($schema as $key => $value) {
            $this->schema[(string) $key] = $value;
        }
    }

    public function testTheWritersOutputIsValid(): void
    {
        $key = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $time = new \DateTimeImmutable('2026-12-24T10:00:00Z');
        $index = new RegistryIndex('test', 3, $time, ['acme-1' => new VendorKey('acme-1', 'Acme', $key, true, 'Rotated.')], [
            'theme:harbour' => new RegistryPackage('theme', 'harbour', ['en' => 'Harbour', 'ar' => 'ميناء'], ['en' => 'A theme.'], 'Acme', 'https://acme.example', [
                new RegistryVersion('2.0.0-rc.1', $time, 'packages/theme/harbour/harbour-2.0.0-rc.1.zip', 99, str_repeat('a', 64), str_repeat('b', 64), 'acme-1', '>=1.0', '*', [], $time, str_repeat('c', 64), 0, new Yank('x', 'low', ['en' => 'y'], null)),
            ]),
        ]);
        $data = json_decode(IndexWriter::json($index), true, 64, JSON_THROW_ON_ERROR);

        self::assertSame([], $this->validate($data, $this->schema, '$'));
        self::assertIsArray($data);
        $data['serial'] = 0;
        $data['extra'] = true;
        self::assertSame(['$.serial: below 1', '$: unknown key extra'], $this->validate($data, $this->schema, '$'));
    }

    public function testTheSchemaUsesTheParsersPatterns(): void
    {
        $defs = $this->schema['$defs'];
        self::assertIsArray($defs);
        $pattern = static function (mixed $def): string {
            self::assertIsArray($def);
            self::assertIsString($def['pattern']);

            return '/' . $def['pattern'] . '/D';
        };
        self::assertSame(IndexParser::NAME, $pattern($defs['name']));
        self::assertSame(IndexParser::KEY_ID, $pattern($defs['keyId']));
        self::assertIsArray($defs['version']);
        self::assertIsArray($defs['version']['properties']);
        self::assertSame(IndexParser::VERSION, $pattern($defs['version']['properties']['version']));
        self::assertIsArray($defs['package']);
        self::assertIsArray($defs['package']['properties']);
        self::assertSame(IndexParser::SLUG, $pattern($defs['package']['properties']['slug']));
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return list<string>
     */
    private function validate(mixed $value, array $schema, string $where): array
    {
        if (isset($schema['$ref'])) {
            self::assertIsString($schema['$ref']);
            $defs = $this->schema['$defs'];
            self::assertIsArray($defs);
            $target = $defs[substr($schema['$ref'], strlen('#/$defs/'))] ?? null;
            self::assertIsArray($target, $schema['$ref']);

            return $this->validate($value, $target, $where);
        }
        $errors = [];
        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = $where . ': not ' . json_encode($schema['const']);
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            $errors[] = $where . ': not in the list';
        }
        $type = $schema['type'] ?? null;
        $ok = match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            null => true,
            default => false,
        };
        if (!$ok) {
            return [...$errors, $where . ': not ' . (is_string($type) ? $type : '?')];
        }
        if (is_string($value)) {
            if (isset($schema['pattern']) && is_string($schema['pattern']) && preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/u', $value) !== 1) {
                $errors[] = $where . ': does not match';
            }
            if (is_int($schema['minLength'] ?? null) && mb_strlen($value) < $schema['minLength'] || is_int($schema['maxLength'] ?? null) && mb_strlen($value) > $schema['maxLength']) {
                $errors[] = $where . ': length';
            }
        }
        if (is_int($value)) {
            if (is_int($schema['minimum'] ?? null) && $value < $schema['minimum']) {
                $errors[] = $where . ': below ' . $schema['minimum'];
            }
            if (is_int($schema['maximum'] ?? null) && $value > $schema['maximum']) {
                $errors[] = $where . ': above ' . $schema['maximum'];
            }
        }
        if (is_array($value) && $type === 'array') {
            if (is_int($schema['minItems'] ?? null) && count($value) < $schema['minItems'] || is_int($schema['maxItems'] ?? null) && count($value) > $schema['maxItems']) {
                $errors[] = $where . ': item count';
            }
            foreach ($value as $i => $item) {
                if (is_array($schema['items'] ?? null)) {
                    $errors = [...$errors, ...$this->validate($item, $schema['items'], $where . '[' . $i . ']')];
                }
            }
        }
        if (is_array($value) && $type === 'object') {
            foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $required) {
                if (is_string($required) && !array_key_exists($required, $value)) {
                    $errors[] = $where . ': missing ' . $required;
                }
            }
            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($value as $key => $item) {
                $key = (string) $key;
                if (is_array($schema['propertyNames'] ?? null)) {
                    $errors = [...$errors, ...$this->validate($key, $schema['propertyNames'], $where . ' key')];
                }
                if (is_array($properties[$key] ?? null)) {
                    $errors = [...$errors, ...$this->validate($item, $properties[$key], $where . '.' . $key)];
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = $where . ': unknown key ' . $key;
                } elseif (is_array($schema['additionalProperties'] ?? null)) {
                    $errors = [...$errors, ...$this->validate($item, $schema['additionalProperties'], $where . '.' . $key)];
                }
            }
        }

        return $errors;
    }
}
