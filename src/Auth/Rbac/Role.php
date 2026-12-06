<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

/**
 * A role with its permissions and the number of users who hold it.
 */
final readonly class Role
{
    /**
     * @param array<string, string> $name language code => name
     * @param array<string, string> $description language code => description
     * @param list<string> $permissions permission keys (empty for super_admin, which holds all implicitly)
     */
    public function __construct(
        public string $slug,
        public array $name,
        public array $description,
        public bool $isSystem,
        public bool $requiresTwoFactor,
        public array $permissions,
        public int $userCount,
    ) {}

    public function isSuperAdmin(): bool
    {
        return $this->slug === SystemRoles::SUPER_ADMIN;
    }

    /**
     * The name in the language, falling back to English, then any language, then the slug.
     */
    public function label(string $locale): string
    {
        return self::pick($this->name, $locale) ?? $this->slug;
    }

    public function describe(string $locale): string
    {
        return self::pick($this->description, $locale) ?? '';
    }

    /**
     * @param array<string, string> $texts
     */
    public static function pick(array $texts, string $locale): ?string
    {
        foreach ([$locale, 'en'] as $code) {
            if (($texts[$code] ?? '') !== '') {
                return $texts[$code];
            }
        }
        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }
}
