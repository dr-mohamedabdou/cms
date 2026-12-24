<?php

declare(strict_types=1);

namespace CmsGovernment;

/**
 * A service as the module shows it, built from an item in the content
 * API's representation (or a theme list's). Values of the wrong shape are
 * dropped, never shown.
 */
final readonly class ServiceView
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** An online application address: https, a host, and no spaces or quotes. */
    private const string HTTPS = '#^https://[^\s/?\#"\'<>\\\\]+(?:[/?\#][^\s"\'<>\\\\]*)?$#Di';

    /**
     * @param list<array{title: string, description: string}> $steps
     * @param list<array{name: string, note: string, optional: bool, url: string, text: string}> $documents
     * @param list<array{label: string, amount: float, note: string}> $fees
     * @param list<string> $channels
     * @param array<string, list<string>> $terms
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $code,
        public array $steps,
        public array $documents,
        public array $fees,
        public ?int $duration,
        public string $unit,
        public array $channels,
        public string $applyUrl,
        public string $phone,
        public string $email,
        public array $terms,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields, terms
     */
    public static function from(array $item): self
    {
        $fields = self::map($item['fields'] ?? []);
        $steps = [];
        foreach (self::rows($fields['steps'] ?? null) as $row) {
            $title = self::text($row, 'title');
            if ($title !== '') {
                $steps[] = ['title' => $title, 'description' => self::text($row, 'description')];
            }
        }
        $documents = [];
        foreach (self::rows($fields['documents'] ?? null) as $row) {
            $name = self::text($row, 'name');
            if ($name === '') {
                continue;
            }
            $link = self::map($row['link'] ?? null);
            $documents[] = [
                'name' => $name,
                'note' => self::text($row, 'note'),
                'optional' => ($row['optional'] ?? false) === true,
                'url' => self::text($link, 'url'),
                'text' => self::text($link, 'text'),
            ];
        }
        $fees = [];
        foreach (self::rows($fields['fees'] ?? null) as $row) {
            $label = self::text($row, 'label');
            $amount = $row['amount'] ?? null;
            if ($label !== '' && (is_int($amount) || is_float($amount)) && $amount >= 0) {
                $fees[] = ['label' => $label, 'amount' => (float) $amount, 'note' => self::text($row, 'note')];
            }
        }
        $channels = [];
        foreach (is_array($fields['channels'] ?? null) ? $fields['channels'] : [] as $channel) {
            if (is_string($channel) && isset(Schema::CHANNELS[$channel])) {
                $channels[] = $channel;
            }
        }
        $unit = self::text($fields, 'duration_unit');
        $duration = $fields['duration'] ?? null;
        $apply = self::text($fields, 'apply_url');
        $email = self::text($fields, 'email');
        $terms = [];
        foreach (self::map($item['terms'] ?? []) as $taxonomy => $uuids) {
            if (!is_string($taxonomy) || !is_array($uuids)) {
                continue;
            }
            foreach ($uuids as $uuid) {
                if (is_string($uuid) && preg_match(self::UUID, $uuid) === 1) {
                    $terms[$taxonomy][] = $uuid;
                }
            }
        }

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            self::text($fields, 'code'),
            $steps,
            $documents,
            $fees,
            is_int($duration) || (is_float($duration) && floor($duration) === $duration) ? (int) $duration : null,
            isset(Schema::UNITS[$unit]) ? $unit : '',
            $channels,
            preg_match(self::HTTPS, $apply) === 1 ? $apply : '',
            self::text($fields, 'phone'),
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            $terms,
        );
    }

    /** Whether the service costs nothing: no fee rows. */
    public function free(): bool
    {
        return $this->fees === [];
    }

    /** Whether the service can be applied for online. */
    public function online(): bool
    {
        return in_array('online', $this->channels, true);
    }

    /**
     * @return array<mixed>
     */
    public static function map(mixed $value): array
    {
        return is_object($value) ? get_object_vars($value) : (is_array($value) ? $value : []);
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $row) {
            $row = self::map($row);
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<mixed> $fields
     */
    private static function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }
}
