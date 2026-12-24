<?php

declare(strict_types=1);

namespace CmsGovernment;

/**
 * A tender as the module shows it, built from an item in the content API's
 * representation (or a theme list's). Its status comes from the dates and
 * the award note: open until bids close, then closed, or awarded once the
 * award is written.
 */
final readonly class TenderView
{
    public const string OPEN = 'open';
    public const string CLOSED = 'closed';
    public const string AWARDED = 'awarded';

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';

    /**
     * @param list<array{label: string, file: string}> $files
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $reference,
        public string $issued,
        public ?\DateTimeImmutable $closes,
        public ?\DateTimeImmutable $opening,
        public ?float $fee,
        public array $files,
        public string $award,
    ) {}

    /**
     * @param array<mixed> $item
     */
    public static function from(array $item): self
    {
        $fields = ServiceView::map($item['fields'] ?? []);
        $files = [];
        foreach (is_array($fields['files'] ?? null) ? $fields['files'] : [] as $row) {
            $row = ServiceView::map($row);
            $file = is_string($row['file'] ?? null) ? strtolower($row['file']) : '';
            if (preg_match(self::UUID, $file) === 1) {
                $files[] = ['label' => is_string($row['label'] ?? null) ? trim($row['label']) : '', 'file' => $file];
            }
        }
        $fee = $fields['fee'] ?? null;
        $issued = is_string($fields['issued'] ?? null) ? $fields['issued'] : '';

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            is_string($fields['reference'] ?? null) ? trim($fields['reference']) : '',
            preg_match(self::DATE, $issued) === 1 ? $issued : '',
            self::time($fields['closes'] ?? null),
            self::time($fields['opening'] ?? null),
            (is_int($fee) || is_float($fee)) && $fee >= 0 ? (float) $fee : null,
            $files,
            is_string($fields['award'] ?? null) ? trim($fields['award']) : '',
        );
    }

    /** open, closed or awarded at $now. A tender without a closing time is closed. */
    public function status(\DateTimeImmutable $now): string
    {
        if ($this->award !== '') {
            return self::AWARDED;
        }

        return $this->closes !== null && $this->closes >= $now ? self::OPEN : self::CLOSED;
    }

    /** A stored date and time (UTC, "2026-12-24T09:00:00Z"), or null. */
    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));

        return $time === false ? null : $time;
    }
}
