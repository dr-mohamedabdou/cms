<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Contracts\I18n\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig helpers for content templates: `media(uuid, language)` gives the data
 * of one public item and `media_list(uuids, language)` of several, in order.
 * Private items and missing UUIDs give nothing, so content never links to a
 * file a visitor cannot open (ADR-026).
 *
 * @internal
 */
final class MediaTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly TranslatorInterface $translator,
    ) {}

    public function getFilters(): array
    {
        return [
            new TwigFilter('file_size', fn(mixed $bytes, string $language): string => is_int($bytes) ? $this->size($bytes, $language) : ''),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('media', fn(mixed $uuid, string $language): ?array => is_string($uuid) ? ($this->list([$uuid], $language)[0] ?? null) : null),
            new TwigFunction('media_list', fn(mixed $uuids, string $language): array => is_array($uuids) ? $this->list(array_values(array_filter($uuids, 'is_string')), $language) : []),
        ];
    }

    /** A file size in the language, such as "1.5 MB". */
    public function size(int $bytes, string $language): string
    {
        [$value, $unit] = match (true) {
            $bytes >= 1024 ** 3 => [$bytes / 1024 ** 3, 'gb'],
            $bytes >= 1024 ** 2 => [$bytes / 1024 ** 2, 'mb'],
            $bytes >= 1024 => [$bytes / 1024, 'kb'],
            default => [$bytes, 'bytes'],
        };
        $formatter = new \NumberFormatter($language, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $unit === 'bytes' ? 0 : 1);
        $number = $formatter->format($value);

        return $this->translator->translate('media.unit.' . $unit, ['size' => $number === false ? (string) $value : $number], $language);
    }

    /**
     * @param list<string> $uuids
     *
     * @return list<array<string, mixed>>
     */
    private function list(array $uuids, string $language): array
    {
        $found = $this->media->findMany($uuids);
        $list = [];
        foreach ($uuids as $uuid) {
            $item = $found[strtolower($uuid)] ?? null;
            if ($item !== null && !$item->isPrivate()) {
                $list[] = $this->presenter->present($item, $language);
            }
        }

        return $list;
    }
}
