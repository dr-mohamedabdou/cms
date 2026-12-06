<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Contracts\I18n\TranslatorInterface;

/**
 * A translator bound to one locale, passed to templates as "i18n".
 * Immutable: no global "current locale" state.
 */
final readonly class LocalizedTranslator
{
    private const array RTL = ['ar', 'fa', 'he', 'ur', 'ps', 'ckb', 'yi', 'dv'];

    /**
     * @param string $locale language code, e.g. "ar" (used for lang and dir)
     * @param string|null $icuLocale ICU locale for formatting, e.g. "ar@numbers=latn"
     */
    public function __construct(private TranslatorInterface $translator, public string $locale, private ?string $icuLocale = null) {}

    /**
     * @param array<string, string|int|float> $parameters
     */
    public function t(string $key, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $this->icuLocale ?? $this->locale);
    }

    public function dir(): string
    {
        return in_array($this->locale, self::RTL, true) ? 'rtl' : 'ltr';
    }

    public function isRtl(): bool
    {
        return $this->dir() === 'rtl';
    }
}
