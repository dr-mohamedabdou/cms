<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Validation\ValidationException;
use Cms\Settings\SettingsService;

/**
 * Reading and URL settings (ADR-027): the front page, items per page and
 * whether the default language's URLs carry a prefix. SettingsService
 * authorizes (`settings.manage`), audits and announces the change, which
 * flushes the page cache.
 */
final readonly class ReadingSettingsService
{
    public function __construct(
        private SettingsService $settings,
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
    ) {}

    /**
     * @return array{front_page: string, per_page: int, prefix_default_language: bool}
     */
    public function current(): array
    {
        $perPage = $this->settings->get(RoutingSettings::READING, 'per_page');

        return [
            'front_page' => $this->settings->string(RoutingSettings::READING, 'front_page'),
            'per_page' => is_int($perPage) ? $perPage : 10,
            'prefix_default_language' => $this->settings->get(RoutingSettings::ROUTING, 'prefix_default_language') === true,
        ];
    }

    /**
     * @param string $frontPage a translation group of routable content, or '' for the latest items
     * @param string $perPage a whole number from 1 to RoutingSettings::MAX_PER_PAGE
     *
     * @throws ValidationException
     */
    public function save(string $frontPage, string $perPage, bool $prefixDefaultLanguage): void
    {
        $errors = [];
        $frontPage = strtolower(trim($frontPage));
        if ($frontPage !== '' && !$this->isFrontPageCandidate($frontPage)) {
            $errors['front_page'] = 'validation.reading.front_page';
        }
        $count = preg_match('/^\d{1,3}$/D', trim($perPage)) === 1 ? (int) trim($perPage) : 0;
        if ($count < 1 || $count > RoutingSettings::MAX_PER_PAGE) {
            $errors['per_page'] = 'validation.reading.per_page';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->settings->setMany(RoutingSettings::READING, ['front_page' => $frontPage, 'per_page' => $count]);
        $this->settings->setMany(RoutingSettings::ROUTING, ['prefix_default_language' => $prefixDefaultLanguage]);
    }

    /** Whether some language of the group is routable, untrashed content. */
    public function isFrontPageCandidate(string $group): bool
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $group) !== 1) {
            return false;
        }
        foreach ($this->items->translations($group) as $item) {
            $type = $this->types->findById($item->typeId);
            if ($type !== null && $type->isRoutable && !$item->isTrashed()) {
                return true;
            }
        }

        return false;
    }
}
