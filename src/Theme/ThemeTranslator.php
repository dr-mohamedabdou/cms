<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Contracts\I18n\TranslatorInterface;

/**
 * Translations for theme templates (THEME_DEVELOPMENT.md §5): the theme's
 * lang/{code}.json, then its parent's, then the core catalogs. Messages use
 * ICU MessageFormat.
 *
 * @internal
 */
final class ThemeTranslator
{
    private const int MAX_CATALOG_BYTES = 524_288;

    /** @var array<string, array<string, string>> "slug@version:code" => messages */
    private array $catalogs = [];

    public function __construct(private readonly TranslatorInterface $core) {}

    /**
     * @param array<string, mixed> $parameters
     */
    public function translate(?ThemeChain $chain, string $key, array $parameters, string $language, string $icuLocale): string
    {
        foreach ($chain->themes ?? [] as $theme) {
            $pattern = $this->catalog($theme, $language)[$key] ?? ($language === 'en' ? null : $this->catalog($theme, 'en')[$key] ?? null);
            if ($pattern !== null) {
                if ($parameters === []) {
                    return $pattern;
                }
                $formatted = \MessageFormatter::formatMessage($icuLocale, $pattern, $parameters);

                return $formatted === false ? $pattern : $formatted;
            }
        }

        $scalars = array_filter($parameters, static fn(mixed $v): bool => is_string($v) || is_int($v) || is_float($v));

        return $this->core->translate($key, $scalars, $this->core->supports($language) ? $icuLocale : 'en');
    }

    /**
     * @return array<string, string>
     */
    private function catalog(ThemeManifest $theme, string $language): array
    {
        $id = $theme->slug . '@' . $theme->version . ':' . $language;
        if (isset($this->catalogs[$id])) {
            return $this->catalogs[$id];
        }
        $messages = [];
        $file = $theme->path . '/lang/' . $language . '.json';
        if (preg_match('/^[a-z]{2,3}$/D', $language) === 1 && is_file($file) && filesize($file) <= self::MAX_CATALOG_BYTES) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                foreach ($data as $key => $message) {
                    if (is_string($key) && is_string($message)) {
                        $messages[$key] = $message;
                    }
                }
            }
        }

        return $this->catalogs[$id] = $messages;
    }
}
