<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Foundation\Paths;

/**
 * ICU translator over PHP-array catalogs in resources/lang/{locale}/messages.php.
 * Phase 5 adds language management and extension catalogs on the same interface.
 */
final class Translator implements TranslatorInterface
{
    public const string FALLBACK = 'en';

    /** @var array<string, array<string, string>> */
    private array $catalogs = [];

    public function __construct(private readonly Paths $paths) {}

    public function translate(string $key, array $parameters, string $locale): string
    {
        $pattern = $this->catalog($locale)[$key] ?? $this->catalog(self::FALLBACK)[$key] ?? null;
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
        return preg_match('/^[a-z]{2,3}$/D', $locale) === 1 && is_file($this->file($locale));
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
            $this->catalogs[$locale] = $catalog;
        }

        return $this->catalogs[$locale];
    }

    private function file(string $locale): string
    {
        return $this->paths->resources('lang/' . $locale . '/messages.php');
    }
}
