<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see of a service or a tender (ADR-042): the Twig functions
 * behind the details blocks, the blocks placed on their pages, the line on
 * list cards and GovernmentService structured data.
 */
final class Display
{
    /**
     * government_service(uuid, language): a service's code, steps,
     * documents, fees, processing time, channels and contacts.
     *
     * @return array<string, mixed>|null
     */
    public function service(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::SERVICE) {
            return null;
        }
        $service = ServiceView::from($item);
        $language = self::language($context, $language ?? $service->language);
        $t = new Texts($context, $language);

        return [
            'id' => 'government-service-' . substr($service->uuid, 0, 8),
            'code' => $service->code,
            'audiences' => self::termNames($context, Schema::AUDIENCE, $language, $service->terms[Schema::AUDIENCE] ?? []),
            'steps' => $service->steps,
            'documents' => $service->documents,
            'fees' => array_map(static fn(array $fee): array => ['label' => $fee['label'], 'amount' => self::amount($context, $language, $fee['amount']), 'note' => $fee['note']], $service->fees),
            'free' => $service->free(),
            'duration' => self::duration($context, $language, $service),
            'channels' => array_map(static fn(string $channel): string => $t('government.channel.' . $channel), $service->channels),
            'apply' => $service->applyUrl,
            'phone' => $service->phone,
            'phone_link' => preg_replace('/[^0-9+]/', '', $service->phone) ?? '',
            'email' => $service->email,
            'text' => [
                'heading' => $t('government.service.heading'),
                'code' => $t('government.service.code'),
                'audience' => $t('government.service.audience'),
                'steps' => $t('government.service.steps'),
                'documents' => $t('government.service.documents'),
                'optional' => $t('government.service.optional'),
                'fees' => $t('government.service.fees'),
                'fee' => $t('government.service.fee'),
                'amount' => $t('government.service.amount'),
                'free' => $t('government.service.free'),
                'duration' => $t('government.service.duration'),
                'channels' => $t('government.service.channels'),
                'apply' => $t('government.service.apply'),
                'new_window' => $t('government.new_window'),
                'contact' => $t('government.service.contact'),
                'phone' => $t('government.service.phone'),
                'email' => $t('government.service.email'),
            ],
        ];
    }

    /**
     * government_tender(uuid, language): a tender's number, status, dates,
     * price of the documents, the documents and the award.
     *
     * @return array<string, mixed>|null
     */
    public function tender(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::TENDER) {
            return null;
        }
        $tender = TenderView::from($item);
        $language = self::language($context, $language ?? $tender->language);
        $t = new Texts($context, $language);
        $files = [];
        foreach ($tender->files as $row) {
            $media = $context->media()->find($row['file'], $language);
            if ($media !== null) {
                $files[] = ['label' => $row['label'] !== '' ? $row['label'] : $media['title'], 'url' => $media['url'], 'type' => strtoupper($media['extension']), 'size' => $media['size']];
            }
        }
        $status = $tender->status($context->clock()->now());

        return [
            'id' => 'government-tender-' . substr($tender->uuid, 0, 8),
            'status' => $status,
            'reference' => $tender->reference,
            'issued' => self::date($context, $tender->issued, $language),
            'closes' => self::time($context, $tender->closes, $language),
            'opening' => self::time($context, $tender->opening, $language),
            'fee' => $tender->fee === null || $tender->fee == 0 ? $t('government.service.free') : self::amount($context, $language, $tender->fee),
            'files' => $files,
            'award' => $tender->award,
            'text' => [
                'heading' => $t('government.tender.heading'),
                'status' => $t('government.tender.status'),
                'state' => $t('government.tender.' . $status),
                'notice' => $t('government.tender.notice_' . $status),
                'reference' => $t('government.tender.reference'),
                'issued' => $t('government.tender.issued'),
                'closes' => $t('government.tender.closes'),
                'opening' => $t('government.tender.opening'),
                'fee' => $t('government.tender.fee'),
                'files' => $t('government.tender.files'),
                'no_files' => $t('government.tender.no_files'),
                'download' => $t('government.download'),
                'award' => $t('government.tender.award'),
            ],
        ];
    }

    /**
     * Filter content.render.blocks: on a service's page the details come
     * first and the feedback question last; on a tender's page the details
     * come first; a feedback block placed on any other page is told which
     * page it is on.
     *
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item = null): array
    {
        if ($item === null) {
            return $blocks;
        }
        $details = match ($item['type']) {
            Schema::SERVICE => Blocks\ServiceDetailsBlock::NAME,
            Schema::TENDER => Blocks\TenderDetailsBlock::NAME,
            default => null,
        };
        $placed = [];
        foreach ($blocks as $i => $block) {
            $name = is_array($block) ? ($block['type'] ?? null) : null;
            if (is_array($block) && ($name === $details || $name === Blocks\FeedbackBlock::NAME)) {
                $block['attrs'] = ['item' => $item['uuid']];
                $blocks[$i] = $block;
                $placed[$name] = true;
            }
        }
        if ($details !== null && !isset($placed[$details])) {
            array_unshift($blocks, ['type' => $details, 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []]);
        }
        if ($item['type'] === Schema::SERVICE && !isset($placed[Blocks\FeedbackBlock::NAME])) {
            $blocks[] = ['type' => Blocks\FeedbackBlock::NAME, 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []];
        }

        return $blocks;
    }

    /**
     * Filter seo.structured_data: a schema.org GovernmentService on a
     * service's page.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $nodes, PluginContext $context, array $item): array
    {
        if ($item['type'] !== Schema::SERVICE) {
            return $nodes;
        }
        $found = $context->content()->find($item['uuid']);
        if ($found === null) {
            return $nodes;
        }
        $service = ServiceView::from($found);
        $site = $context->site();
        $language = $item['language'];
        $provider = ['@type' => 'GovernmentOrganization', 'name' => $site->name, 'url' => $site->url('/')];
        $node = [
            '@type' => 'GovernmentService',
            'name' => $service->title,
            'url' => $item['url'],
            'provider' => $provider,
        ];
        if ($service->excerpt !== '') {
            $node['description'] = $service->excerpt;
        }
        if ($service->code !== '') {
            $node['identifier'] = $service->code;
        }
        $categories = self::termNames($context, Schema::CATEGORY, $language, $service->terms[Schema::CATEGORY] ?? []);
        if ($categories !== []) {
            $node['serviceType'] = $categories[0];
        }
        $audiences = self::termNames($context, Schema::AUDIENCE, $language, $service->terms[Schema::AUDIENCE] ?? []);
        if ($audiences !== []) {
            $node['audience'] = array_map(static fn(string $name): array => ['@type' => 'Audience', 'audienceType' => $name], $audiences);
        }
        $channels = [];
        if ($service->applyUrl !== '') {
            $channels[] = ['@type' => 'ServiceChannel', 'name' => self::t($context, $language, 'government.channel.online'), 'serviceUrl' => $service->applyUrl];
        }
        if ($service->phone !== '') {
            $channels[] = ['@type' => 'ServiceChannel', 'name' => self::t($context, $language, 'government.channel.phone'), 'servicePhone' => ['@type' => 'ContactPoint', 'telephone' => $service->phone]];
        }
        if ($channels !== []) {
            $node['availableChannel'] = $channels;
        }
        $currency = self::currency($context);
        $offers = [];
        foreach ($service->free() ? [['label' => self::t($context, $language, 'government.service.free'), 'amount' => 0.0, 'note' => '']] : $service->fees as $fee) {
            $offer = ['@type' => 'Offer', 'name' => $fee['label'], 'price' => $fee['amount']];
            if ($currency !== '') {
                $offer['priceCurrency'] = $currency;
            }
            $offers[] = $offer;
        }
        $node['offers'] = $offers;
        $nodes[] = $node;

        return $nodes;
    }

    /**
     * Hook theme.card_meta: a service's code; a tender's number and its
     * closing date or status.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        $type = $item['type'] ?? null;
        if ($type === Schema::SERVICE) {
            $service = ServiceView::from($item);
            $language = self::language($context, $service->language);
            $parts = array_filter([
                $service->code,
                $service->online() ? self::t($context, $language, 'government.card.online') : '',
            ], static fn(string $part): bool => $part !== '');
        } elseif ($type === Schema::TENDER) {
            $tender = TenderView::from($item);
            $language = self::language($context, $tender->language);
            $status = $tender->status($context->clock()->now());
            $closes = self::time($context, $tender->closes, $language);
            $parts = array_filter([
                $tender->reference,
                $status === TenderView::OPEN && $closes !== null ? self::t($context, $language, 'government.card.closes', ['date' => $closes['text']]) : self::t($context, $language, 'government.tender.' . $status),
            ], static fn(string $part): bool => $part !== '');
        } else {
            return '';
        }
        if ($parts === []) {
            return '';
        }

        return '<p class="card-subtitle text-body-secondary small mb-2 government-card-meta">' . htmlspecialchars(implode(' · ', $parts), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }

    /** The currency code from the settings, or "" to show amounts alone. */
    public static function currency(PluginContext $context): string
    {
        $currency = $context->settings()->get('currency');

        return is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : '';
    }

    /** An amount in the language's digits, with the currency code when one is set. */
    public static function amount(PluginContext $context, string $language, float $amount): string
    {
        $currency = self::currency($context);

        return self::t($context, $language, $currency === '' ? 'government.amount' : 'government.amount_currency', ['amount' => $amount, 'currency' => $currency]);
    }

    /** The processing time as words, or "" when none is given. */
    public static function duration(PluginContext $context, string $language, ServiceView $service): string
    {
        if ($service->unit === 'immediate') {
            return self::t($context, $language, 'government.duration.immediate');
        }
        if ($service->unit === '' || $service->duration === null) {
            return '';
        }

        return self::t($context, $language, 'government.duration.' . $service->unit, ['count' => $service->duration]);
    }

    /**
     * The names of the terms, in the taxonomy's order.
     *
     * @param list<string> $uuids
     *
     * @return list<string>
     */
    public static function termNames(PluginContext $context, string $taxonomy, string $language, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        $names = [];
        foreach ($context->content()->terms($taxonomy, $language) as $term) {
            if (in_array($term['uuid'], $uuids, true)) {
                $names[] = $term['name'];
            }
        }

        return $names;
    }

    /** A date (YYYY-MM-DD) in the language's medium style, or "". */
    public static function date(PluginContext $context, string $date, string $language): string
    {
        if ($date === '') {
            return '';
        }
        try {
            $value = new \DateTimeImmutable($date . ' 12:00', new \DateTimeZone($context->site()->timezone));
        } catch (\Exception) {
            return '';
        }

        return $context->formatDate($value, $language);
    }

    /**
     * A date and time for a <time> element: its text in the language and
     * its ISO 8601 value in the site's time zone.
     *
     * @return array{text: string, datetime: string}|null
     */
    public static function time(PluginContext $context, ?\DateTimeImmutable $time, string $language): ?array
    {
        if ($time === null) {
            return null;
        }

        return [
            'text' => $context->formatDate($time, $language, 'long', 'short'),
            'datetime' => $time->setTimezone(new \DateTimeZone($context->site()->timezone))->format('Y-m-d\TH:i:sP'),
        ];
    }

    /** A site path as an address with the base path; other values unchanged. */
    public static function url(PluginContext $context, string $path): string
    {
        return str_starts_with($path, '/') && !str_starts_with($path, '//') ? $context->visitor()->url($path) : $path;
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }

    /**
     * @param array<string, int|float|string> $parameters
     */
    public static function t(PluginContext $context, string $language, string $key, array $parameters = []): string
    {
        return $context->translate($key, $parameters, $language);
    }
}
