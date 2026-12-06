<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Database\Connection;

/**
 * Storage for {prefix}languages. Rows are cached for the process; every write
 * clears the cache.
 *
 * @internal
 */
final class LanguageRepository
{
    public const string TABLE = 'languages';

    /** @var array<string, Language>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db) {}

    /**
     * Every language, in display order.
     *
     * @return array<string, Language> code => language
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->table(self::TABLE)->orderBy('sort')->orderBy('code')->get() as $row) {
                $language = Language::fromRow($row);
                $this->cache[$language->code] = $language;
            }
        }

        return $this->cache;
    }

    public function find(string $code): ?Language
    {
        return $this->all()[$code] ?? null;
    }

    /**
     * @return list<Language>
     */
    public function enabled(): array
    {
        return array_values(array_filter($this->all(), static fn(Language $l): bool => $l->isEnabled));
    }

    public function default(): ?Language
    {
        foreach ($this->all() as $language) {
            if ($language->isDefault) {
                return $language;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): void
    {
        $this->db->table(self::TABLE)->insert($values);
        $this->cache = null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(string $code, array $values): void
    {
        $this->db->table(self::TABLE)->where('code', $code)->update($values);
        $this->cache = null;
    }

    public function makeDefault(string $code, \DateTimeImmutable $now): void
    {
        $this->db->transaction(function (Connection $db) use ($code, $now): void {
            $db->table(self::TABLE)->where('is_default', true)->update(['is_default' => false, 'updated_at' => $now]);
            $db->table(self::TABLE)->where('code', $code)->update(['is_default' => true, 'is_enabled' => true, 'updated_at' => $now]);
        });
        $this->cache = null;
    }

    public function urlPrefixTaken(string $prefix, ?string $exceptCode): bool
    {
        $query = $this->db->table(self::TABLE)->where('url_prefix', $prefix);
        if ($exceptCode !== null) {
            $query->where('code', '!=', $exceptCode);
        }

        return $query->exists();
    }

    public function forget(): void
    {
        $this->cache = null;
    }
}
