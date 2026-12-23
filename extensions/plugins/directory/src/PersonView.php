<?php

declare(strict_types=1);

namespace CmsDirectory;

/**
 * A person's profile as the module shows it, built from an item in the
 * content API's representation (or a theme list's). Contact details are
 * kept only when the site shows them (see Privacy), and are cleaned up for
 * mailto: and tel: links.
 */
final readonly class PersonView
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $sortName,
        public string $position,
        public ?string $unit,
        public bool $head,
        public ?string $manager,
        public string $email,
        public string $phone,
        public string $office,
        public ?string $photo,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields
     */
    public static function from(array $item, Privacy $privacy): self
    {
        $fields = self::fields($item);
        $email = self::text($fields, 'email');
        $phone = self::text($fields, 'phone');
        $title = is_string($item['title'] ?? null) ? $item['title'] : '';

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            $title,
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            self::text($fields, 'sort_name') !== '' ? self::text($fields, 'sort_name') : $title,
            self::text($fields, 'position'),
            self::reference($fields['unit'] ?? null),
            ($fields['head'] ?? false) === true,
            self::reference($fields['manager'] ?? null),
            $privacy->showEmail && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            $privacy->showPhone ? self::phone($phone) : '',
            self::text($fields, 'office'),
            self::reference($fields['photo'] ?? null),
        );
    }

    /** The number for a tel: link: digits and a leading +. */
    public function dial(): string
    {
        $digits = preg_replace('/[^0-9]/', '', $this->phone) ?? '';

        return $digits === '' ? '' : (str_starts_with(ltrim($this->phone), '+') ? '+' : '') . $digits;
    }

    /**
     * Family and given names from a sort name written "Family, Given".
     *
     * @return array{string, string}
     */
    public function names(): array
    {
        $parts = array_map('trim', explode(',', $this->sortName, 2));

        return count($parts) === 2 ? [$parts[0], $parts[1]] : [$this->sortName, ''];
    }

    /**
     * @param array<mixed> $item
     *
     * @return array<mixed>
     */
    public static function fields(array $item): array
    {
        $fields = $item['fields'] ?? [];

        return is_object($fields) ? get_object_vars($fields) : (is_array($fields) ? $fields : []);
    }

    /**
     * @param array<mixed> $fields
     */
    public static function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /** A related item's UUID: relations are stored as lists, media as one UUID. */
    public static function reference(mixed $value): ?string
    {
        $value = is_array($value) ? ($value[0] ?? null) : $value;

        return is_string($value) && preg_match(self::UUID, strtolower($value)) === 1 ? strtolower($value) : null;
    }

    /** A phone number with only digits, spaces and + ( ) - . / left. */
    private static function phone(string $phone): string
    {
        $phone = trim($phone);

        return preg_match('/^\+?[0-9][0-9 ()\-.\/]{2,39}$/D', $phone) === 1 ? $phone : '';
    }
}
