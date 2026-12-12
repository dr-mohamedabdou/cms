<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;

/**
 * ICU translator over PHP-array catalogs in resources/lang/{code}/messages.php.
 * The locale may carry ICU keywords ("ar@numbers=latn"): the catalog is chosen
 * by the language code before "@", and numbers in messages follow the keywords.
 */
final class Translator implements TranslatorInterface
{
    public const string FALLBACK = 'en';

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(private readonly Paths $paths, private readonly ?Application $app = null) {}

    public function translate(string $key, array $parameters, string $locale): string
    {
        $pattern = $this->catalog(self::code($locale))[$key] ?? $this->catalog(self::FALLBACK)[$key] ?? null;
        if ($pattern === null) {
            return $key;
        }
        if ($parameters === []) {
            return $pattern;
        }
        $formatted = \MessageFormatter::formatMessage($locale, $pattern, $parameters);

        return $formatted === false ? $pattern : $formatted;
    }

    public function supports(string $locale): bool
    {
        $code = self::code($locale);

        return preg_match('/^[a-z]{2,3}$/D', $code) === 1 && is_file($this->file($code));
    }

    /**
     * Language codes that have an admin catalog (the possible admin languages).
     *
     * @return list<string>
     */
    public function available(): array
    {
        $codes = [];
        foreach (glob($this->paths->resources('lang/*/messages.php')) ?: [] as $file) {
            $code = basename(dirname($file));
            if (preg_match('/^[a-z]{2,3}$/D', $code) === 1) {
                $codes[] = $code;
            }
        }
        sort($codes);

        return $codes;
    }

    private static function code(string $locale): string
    {
        return explode('@', $locale, 2)[0];
    }

    /**
     * @return array<string, string>
     */
    private function catalog(string $locale): array
    {
        if (!isset($this->catalogs[$locale])) {
            $messages = $this->supports($locale) ? require $this->file($locale) : [];
            $catalog = [];
            foreach (is_array($messages) ? $messages : [] as $key => $message) {
                if (is_string($key) && is_string($message)) {
                    $catalog[$key] = $message;
                }
            }
            foreach ($this->app?->providersImplementing(TranslationCatalogProviderInterface::class) ?? [] as $provider) {
                // Extensions add messages; they never replace the core's.
                $catalog += $provider->translations($locale);
            }
            $this->catalogs[$locale] = $catalog;
        }

        return $this->catalogs[$locale];
    }

    private function file(string $locale): string
    {
        return $this->paths->resources('lang/' . $locale . '/messages.php');
    }
}
