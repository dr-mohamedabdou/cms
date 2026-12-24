<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Extension\ExtensionException;

/**
 * Reads a registry index (docs/MARKETPLACE.md §2) and refuses anything that
 * does not follow the format exactly: unknown or missing keys, values of the
 * wrong kind, unsafe download paths, and more than the limits allow. The
 * signature is checked before, by {@see IndexSignature}.
 *
 * @internal
 */
final class IndexParser
{
    public const int MAX_BYTES = 8 * 1024 * 1024;
    public const int MAX_PACKAGES = 5000;
    public const int MAX_VERSIONS = 50;
    public const int MAX_VENDORS = 500;

    public const string NAME = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    public const string SLUG = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    public const string KEY_ID = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,95}$/D';
    public const string VERSION = '/^\d{1,5}\.\d{1,5}\.\d{1,5}(?:-[0-9A-Za-z.-]{1,40})?$/D';
    private const string SHA256 = '/^[0-9a-f]{64}$/D';
    private const string TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D';
    private const string CONSTRAINT = '/^[0-9A-Za-z.*^~<>=!|, -]{1,100}$/D';
    private const string CAPABILITY = '/^[a-z][a-z0-9]*(?:[._][a-z0-9]+)*$/D';
    /** A relative download path: safe segments, no `..`, no leading `/`. */
    private const string PATH = '/^(?:[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\/){0,8}[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\.zip$/D';
    private const array TYPES = ['plugin', 'theme'];

    private function __construct() {}

    /**
     * @param bool $draft accept serial 0: a registry workspace's draft that was never built
     *
     * @throws ExtensionException marketplace.error.index_invalid
     */
    public static function parse(string $json, string $expectedRegistry, bool $draft = false): RegistryIndex
    {
        if (strlen($json) > self::MAX_BYTES) {
            self::fail('the index is larger than 8 MB');
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            self::fail('the index is not valid JSON');
        }
        $data = self::object($data, 'index', ['format', 'registry', 'serial', 'built_at', 'vendors', 'packages']);
        if ($data['format'] !== RegistryIndex::FORMAT) {
            self::fail('unsupported format');
        }
        $registry = self::string($data['registry'], 'registry', self::NAME);
        if ($registry !== $expectedRegistry) {
            self::fail(sprintf('the index is for registry "%s", not "%s"', $registry, $expectedRegistry));
        }
        $serial = $data['serial'];
        if (!is_int($serial) || $serial < ($draft ? 0 : 1)) {
            self::fail('serial must be a positive whole number');
        }

        $vendors = [];
        $list = $data['vendors'];
        if (!is_array($list) || ($list !== [] && array_is_list($list)) || count($list) > self::MAX_VENDORS) {
            self::fail('vendors must be an object of at most ' . self::MAX_VENDORS . ' keys');
        }
        foreach ($list as $keyId => $vendor) {
            $keyId = (string) $keyId;
            if (preg_match(self::KEY_ID, $keyId) !== 1) {
                self::fail('invalid vendor key id');
            }
            $vendors[$keyId] = self::vendor($keyId, $vendor);
        }

        $packages = [];
        if (!is_array($data['packages']) || !array_is_list($data['packages']) || count($data['packages']) > self::MAX_PACKAGES) {
            self::fail('packages must be a list of at most ' . self::MAX_PACKAGES);
        }
        foreach ($data['packages'] as $i => $package) {
            $parsed = self::package($package, 'packages[' . $i . ']', $vendors);
            $key = $parsed->type . ':' . $parsed->slug;
            if (isset($packages[$key])) {
                self::fail('the package ' . $key . ' is listed twice');
            }
            $packages[$key] = $parsed;
        }

        return new RegistryIndex($registry, $serial, self::time($data['built_at'], 'built_at'), $vendors, $packages);
    }

    private static function vendor(string $keyId, mixed $value): VendorKey
    {
        $where = 'vendors.' . $keyId;
        $data = self::object($value, $where, ['vendor', 'public_key', 'revoked'], ['revoked_reason']);
        $key = base64_decode(self::string($data['public_key'], $where . '.public_key'), true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            self::fail($where . '.public_key is not an Ed25519 public key');
        }
        if (!is_bool($data['revoked'])) {
            self::fail($where . '.revoked must be true or false');
        }
        $reason = $data['revoked_reason'] ?? null;

        return new VendorKey(
            $keyId,
            self::text($data['vendor'], $where . '.vendor', 200),
            $key,
            $data['revoked'],
            $reason === null ? null : self::text($reason, $where . '.revoked_reason', 500),
        );
    }

    /**
     * @param array<string, VendorKey> $vendors
     */
    private static function package(mixed $value, string $where, array $vendors): RegistryPackage
    {
        $data = self::object($value, $where, ['type', 'slug', 'name', 'summary', 'vendor', 'versions'], ['homepage']);
        $type = $data['type'];
        if (!in_array($type, self::TYPES, true)) {
            self::fail($where . '.type must be plugin or theme');
        }
        $slug = self::string($data['slug'], $where . '.slug', self::SLUG);
        $homepage = $data['homepage'] ?? null;
        if ($homepage !== null) {
            $homepage = self::string($homepage, $where . '.homepage');
            if (strlen($homepage) > 300 || !str_starts_with($homepage, 'https://') || filter_var($homepage, FILTER_VALIDATE_URL) === false) {
                self::fail($where . '.homepage must be an https address');
            }
        }
        $versions = $data['versions'];
        if (!is_array($versions) || !array_is_list($versions) || $versions === [] || count($versions) > self::MAX_VERSIONS) {
            self::fail($where . '.versions must list 1 to ' . self::MAX_VERSIONS . ' versions');
        }
        $parsed = [];
        foreach ($versions as $i => $version) {
            $entry = self::version($version, $where . '.versions[' . $i . ']', $vendors);
            if (isset($parsed[$entry->version])) {
                self::fail($where . ' lists version ' . $entry->version . ' twice');
            }
            $parsed[$entry->version] = $entry;
        }
        uksort($parsed, static fn(string $a, string $b): int => version_compare($b, $a));

        return new RegistryPackage(
            $type,
            $slug,
            self::localized($data['name'], $where . '.name', 120),
            self::localized($data['summary'], $where . '.summary', 500),
            self::text($data['vendor'], $where . '.vendor', 200),
            $homepage,
            array_values($parsed),
        );
    }

    /**
     * @param array<string, VendorKey> $vendors
     */
    private static function version(mixed $value, string $where, array $vendors): RegistryVersion
    {
        $data = self::object($value, $where, ['version', 'released_at', 'download', 'size', 'archive_sha256', 'checksum', 'key_id', 'requires', 'capabilities', 'review'], ['yanked']);
        $version = self::string($data['version'], $where . '.version', self::VERSION);
        $download = self::string($data['download'], $where . '.download');
        if (preg_match(self::PATH, $download) !== 1 || preg_match('#(^|/)\.\.?(/|$)#', $download) === 1) {
            self::fail($where . '.download must be a relative path to a .zip file');
        }
        $size = $data['size'];
        if (!is_int($size) || $size < 1 || $size > 20 * 1024 * 1024) {
            self::fail($where . '.size must be 1 byte to 20 MB');
        }
        $keyId = self::string($data['key_id'], $where . '.key_id', self::KEY_ID);
        if (!isset($vendors[$keyId])) {
            self::fail($where . '.key_id names a vendor key the index does not list');
        }
        $requires = self::object($data['requires'], $where . '.requires', ['cms', 'php']);
        $capabilities = $data['capabilities'];
        if (!is_array($capabilities) || !array_is_list($capabilities) || count($capabilities) > 50) {
            self::fail($where . '.capabilities must be a list');
        }
        $capabilities = array_values(array_unique(array_map(static fn(mixed $capability): string => self::string($capability, $where . '.capabilities', self::CAPABILITY), $capabilities)));
        $review = self::object($data['review'], $where . '.review', ['reviewed_at', 'report_sha256', 'findings_accepted']);
        if (!is_int($review['findings_accepted']) || $review['findings_accepted'] < 0) {
            self::fail($where . '.review.findings_accepted must be a whole number');
        }
        $yank = ($data['yanked'] ?? null) === null ? null : self::yank($data['yanked'], $where . '.yanked');

        return new RegistryVersion(
            $version,
            self::time($data['released_at'], $where . '.released_at'),
            $download,
            $size,
            self::string($data['archive_sha256'], $where . '.archive_sha256', self::SHA256),
            self::string($data['checksum'], $where . '.checksum', self::SHA256),
            $keyId,
            self::string($requires['cms'], $where . '.requires.cms', self::CONSTRAINT),
            self::string($requires['php'], $where . '.requires.php', self::CONSTRAINT),
            $capabilities,
            self::time($review['reviewed_at'], $where . '.review.reviewed_at'),
            self::string($review['report_sha256'], $where . '.review.report_sha256', self::SHA256),
            $review['findings_accepted'],
            $yank,
        );
    }

    private static function yank(mixed $value, string $where): Yank
    {
        $data = self::object($value, $where, ['reason'], ['severity', 'advisory', 'fixed_in']);
        $severity = $data['severity'] ?? null;
        if ($severity !== null && !in_array($severity, Yank::SEVERITIES, true)) {
            self::fail($where . '.severity must be low, medium, high or critical');
        }
        $advisory = ($data['advisory'] ?? null) === null ? [] : self::localized($data['advisory'], $where . '.advisory', 2000);
        $fixedIn = ($data['fixed_in'] ?? null) === null ? null : self::string($data['fixed_in'], $where . '.fixed_in', self::VERSION);

        /** @var string|null $severity */
        return new Yank(self::text($data['reason'], $where . '.reason', 500), $severity, $advisory, $fixedIn);
    }

    /**
     * @param list<string> $required
     * @param list<string> $optional
     *
     * @return array<string, mixed>
     */
    private static function object(mixed $value, string $where, array $required, array $optional = []): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::fail($where . ' must be an object');
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $value)) {
                self::fail($where . '.' . $key . ' is missing');
            }
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $required, true) && !in_array($key, $optional, true)) {
                self::fail($where . ' has an unknown key "' . mb_substr((string) $key, 0, 40) . '"');
            }
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function string(mixed $value, string $where, ?string $pattern = null): string
    {
        if (!is_string($value) || ($pattern !== null && preg_match($pattern, $value) !== 1)) {
            self::fail($where . ' is invalid');
        }

        return $value;
    }

    /** Plain text: no control characters, at most $max characters. */
    private static function text(mixed $value, string $where, int $max): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max || preg_match('/[\p{Cc}]/u', $value) === 1) {
            self::fail($where . ' must be plain text of at most ' . $max . ' characters');
        }

        return $value;
    }

    /**
     * @return array<string, string> locale => text, English required
     */
    private static function localized(mixed $value, string $where, int $max): array
    {
        $data = self::object($value, $where, ['en'], ['ar']);
        $texts = [];
        foreach ($data as $locale => $text) {
            $texts[$locale] = self::text($text, $where . '.' . $locale, $max);
        }

        return $texts;
    }

    private static function time(mixed $value, string $where): \DateTimeImmutable
    {
        $text = self::string($value, $where, self::TIME);
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $text, new \DateTimeZone('UTC'));
        if ($time === false || $time->format('Y-m-d\TH:i:s\Z') !== $text) {
            self::fail($where . ' is not a valid time');
        }

        return $time;
    }

    private static function fail(string $detail): never
    {
        throw new ExtensionException('marketplace.error.index_invalid', ['detail' => $detail]);
    }
}
