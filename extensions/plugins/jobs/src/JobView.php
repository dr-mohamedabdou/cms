<?php

declare(strict_types=1);

namespace CmsJobs;

/**
 * A vacancy's details as shown to visitors, built from an item's fields as
 * the content API or a theme list gives them.
 */
final readonly class JobView
{
    /**
     * @param array{url: string, text: string}|null $apply
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public ?\DateTimeImmutable $closes,
        public string $employment,
        public string $location,
        public bool $remote,
        public string $salary,
        public string $reference,
        public ?array $apply,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields
     */
    public static function from(array $item): self
    {
        $fields = $item['fields'] ?? [];
        $fields = is_object($fields) ? get_object_vars($fields) : (is_array($fields) ? $fields : []);
        $string = static fn(mixed $value): string => is_string($value) ? $value : '';
        $closes = is_string($fields['closes'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $fields['closes'], new \DateTimeZone('UTC')) : false;
        $apply = $fields['apply'] ?? null;
        $employment = $string($fields['employment'] ?? null);

        return new self(
            $string($item['uuid'] ?? null),
            $string($item['title'] ?? null),
            $string($item['language'] ?? null),
            $string($item['url'] ?? null) !== '' ? $string($item['url']) : $string($item['path'] ?? null),
            $string($item['excerpt'] ?? null),
            $closes === false ? null : $closes,
            isset(Schema::EMPLOYMENT[$employment]) ? $employment : '',
            $string($fields['location'] ?? null),
            ($fields['remote'] ?? false) === true,
            $string($fields['salary'] ?? null),
            $string($fields['reference'] ?? null),
            is_array($apply) && is_string($apply['url'] ?? null) && $apply['url'] !== '' ? ['url' => $apply['url'], 'text' => $string($apply['text'] ?? null)] : null,
        );
    }

    public function open(\DateTimeImmutable $now): bool
    {
        return $this->closes === null || $this->closes >= $now;
    }
}
