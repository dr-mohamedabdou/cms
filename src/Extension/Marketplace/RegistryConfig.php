<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Foundation\Config\Config;

/**
 * The registries of security.extensions.registries (configuration file
 * only, like the install policy):
 *
 *     'registries' => [
 *         'example' => ['index' => 'https://registry.example.com/index.json', 'public_key' => '<base64>'],
 *     ],
 *
 * The order is the priority: a package listed by two registries belongs to
 * the first. An entry that is not valid is left out and reported.
 *
 * @internal
 */
final readonly class RegistryConfig
{
    public function __construct(private Config $config) {}

    /**
     * @return array<string, RegistrySource>
     */
    public function sources(): array
    {
        return $this->read()[0];
    }

    public function source(string $name): ?RegistrySource
    {
        return $this->sources()[$name] ?? null;
    }

    /**
     * @return list<string> names of entries left out
     */
    public function invalid(): array
    {
        return $this->read()[1];
    }

    /**
     * @return array{0: array<string, RegistrySource>, 1: list<string>}
     */
    private function read(): array
    {
        $entries = $this->config->get('security.extensions.registries', []);
        $sources = [];
        $invalid = [];
        foreach (is_array($entries) ? $entries : [] as $name => $entry) {
            $name = (string) $name;
            $location = is_array($entry) && is_string($entry['index'] ?? null) ? $entry['index'] : '';
            $key = is_array($entry) && is_string($entry['public_key'] ?? null) ? base64_decode($entry['public_key'], true) : false;
            $remote = str_starts_with($location, 'https://') && filter_var($location, FILTER_VALIDATE_URL) !== false
                && !str_contains($location, '?') && !str_contains($location, '#') && !str_contains($location, '@');
            $local = !$remote && str_starts_with($location, '/') && !str_contains($location, '..');
            if (preg_match(IndexParser::NAME, $name) !== 1 || strlen($name) > 64 || (!$remote && !$local)
                || !is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                $invalid[] = mb_substr($name, 0, 64);

                continue;
            }
            $sources[$name] = new RegistrySource($name, $location, $key);
        }

        return [$sources, $invalid];
    }
}
