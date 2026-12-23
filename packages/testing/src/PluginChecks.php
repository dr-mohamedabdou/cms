<?php

declare(strict_types=1);

namespace Cms\Testing;

use Cms\Extension\Package\ApiUsageScanner;
use Cms\Extension\Plugin\ManifestValidator;

/**
 * Checks of a plugin's files that need no database: the manifest, the use of
 * the public API only, and the translations. Each returns a list of problems,
 * empty when the plugin passes.
 */
final class PluginChecks
{
    private function __construct() {}

    /**
     * Every problem the three checks find.
     *
     * @return list<string>
     */
    public static function all(string $directory): array
    {
        return [...self::manifest($directory), ...self::apiUsage($directory), ...self::translations($directory)];
    }

    /**
     * Problems with plugin.json, as translation keys with their parameters.
     *
     * @return list<string>
     */
    public static function manifest(string $directory): array
    {
        $problems = [];
        foreach (ManifestValidator::load($directory)['errors'] as [$key, $parameters]) {
            $problems[] = 'plugin.json: ' . $key . ($parameters === [] ? '' : ' ' . json_encode($parameters, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return $problems;
    }

    /**
     * References to core classes outside the public API. Only Cms\Contracts\*
     * and Cms\Extension\Api\* may be used, and Cms\Testing\* in tests/.
     *
     * @return list<string>
     */
    public static function apiUsage(string $directory): array
    {
        $problems = [];
        foreach (ApiUsageScanner::scan($directory) as $problem) {
            $problems[] = sprintf('%s:%d uses %s, which is not part of the public API', $problem['file'], $problem['line'], $problem['name']);
        }

        return $problems;
    }

    /**
     * lang/en.json and lang/ar.json must exist, hold only keys that start with
     * the plugin's slug, and have the same keys.
     *
     * @return list<string>
     */
    public static function translations(string $directory): array
    {
        $slug = self::slug($directory);
        $problems = [];
        $keys = [];
        foreach (['en', 'ar'] as $code) {
            $file = $directory . '/lang/' . $code . '.json';
            if (!is_file($file)) {
                $problems[] = 'lang/' . $code . '.json is missing: every plugin ships English and Arabic strings';
                continue;
            }
            try {
                $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $problems[] = 'lang/' . $code . '.json is not valid JSON: ' . $e->getMessage();
                continue;
            }
            if (!is_array($data)) {
                $problems[] = 'lang/' . $code . '.json is not an object of strings';
                continue;
            }
            $keys[$code] = [];
            foreach ($data as $key => $value) {
                $key = (string) $key;
                if ($slug !== '' && !str_starts_with($key, $slug . '.')) {
                    $problems[] = sprintf('lang/%s.json: the key "%s" does not start with "%s."', $code, $key, $slug);
                }
                if (!is_string($value)) {
                    $problems[] = sprintf('lang/%s.json: the value of "%s" is not a string', $code, $key);
                }
                $keys[$code][] = $key;
            }
        }
        if (isset($keys['en'], $keys['ar'])) {
            foreach (array_diff($keys['en'], $keys['ar']) as $key) {
                $problems[] = sprintf('lang/ar.json lacks "%s"', $key);
            }
            foreach (array_diff($keys['ar'], $keys['en']) as $key) {
                $problems[] = sprintf('lang/en.json lacks "%s"', $key);
            }
        }

        return $problems;
    }

    /**
     * The slug in the plugin's manifest, or '' when it cannot be read.
     */
    public static function slug(string $directory): string
    {
        $manifest = ManifestValidator::load($directory)['manifest'];

        return $manifest === null ? '' : $manifest->slug;
    }
}
