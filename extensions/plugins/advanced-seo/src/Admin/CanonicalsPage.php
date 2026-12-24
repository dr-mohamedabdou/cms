<?php

declare(strict_types=1);

namespace CmsAdvancedSeo\Admin;

use Cms\Extension\Api\PluginContext;
use CmsAdvancedSeo\Auditor;
use CmsAdvancedSeo\Canonicals;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Canonical addresses (ADR-041), at /admin/ext/advanced-seo/canonicals: a
 * live page's canonical address is another live page of the site or an
 * https address elsewhere. Changes are audited and empty the page cache.
 */
final class CanonicalsPage
{
    public const string PATH = '/admin/ext/advanced-seo/canonicals';
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $values = ['page' => '', 'target' => ''];
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $values = ['page' => trim($http->input($request, 'page')), 'target' => trim($http->input($request, 'target'))];
            $errors = $this->add($context, $values['page'], $values['target']);
            if ($errors === []) {
                $http->flash($request, 'success', 'advanced-seo.canonical.added');

                return $http->redirect($request, self::PATH);
            }
        }

        return $http->admin($request, '@advanced-seo/admin/canonicals.html.twig', [
            'page_title' => 'advanced-seo.canonical.title',
            'mappings' => $this->rows($context),
            'values' => $values,
            'errors' => $errors,
            'full' => (new Canonicals($context))->count() >= Canonicals::MAX,
        ], $errors === [] ? 200 : 422);
    }

    public function delete(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $item = strtolower($http->parameter($request, 'item'));
        $mapping = preg_match(self::UUID, $item) === 1 ? (new Canonicals($context))->forItem($item) : null;
        if ($mapping === null) {
            $http->flash($request, 'danger', 'advanced-seo.canonical.unknown');

            return $http->redirect($request, self::PATH);
        }
        $context->database()->table('canonicals')->where('item', $item)->delete();
        $context->audit()->record('canonical_deleted', 'content', $item, ['target' => $mapping['target_url'] ?? $mapping['target_item']]);
        self::changed($context, $item);
        $http->flash($request, 'success', 'advanced-seo.canonical.deleted');

        return $http->redirect($request, self::PATH);
    }

    /**
     * Validates and stores a mapping.
     *
     * @return array<string, string> errors by field
     */
    private function add(PluginContext $context, string $page, string $target): array
    {
        $errors = [];
        $source = null;
        if ($page === '') {
            $errors['page'] = 'validation.required';
        } else {
            $resolved = $context->content()->resolvePath($page);
            $source = $resolved['status'] === 'ok' && $resolved['item'] !== null && $context->content()->live($resolved['item']) !== null ? $resolved['item'] : null;
            if ($source === null) {
                $errors['page'] = 'advanced-seo.canonical.page_invalid';
            } elseif ((new Canonicals($context))->forItem($source) !== null) {
                $errors['page'] = 'advanced-seo.canonical.page_taken';
            }
        }
        $targetItem = null;
        $targetUrl = null;
        if ($target === '') {
            $errors['target'] = 'validation.required';
        } elseif (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            $resolved = $context->content()->resolvePath($target);
            $targetItem = $resolved['status'] === 'ok' ? $resolved['item'] : null;
            if ($targetItem === null || $context->content()->live($targetItem) === null) {
                $errors['target'] = 'advanced-seo.canonical.target_page_invalid';
            } elseif ($targetItem === $source) {
                $errors['target'] = 'advanced-seo.canonical.target_self';
            }
        } elseif (self::isHttpsUrl($target)) {
            $targetUrl = $target;
        } else {
            $errors['target'] = 'advanced-seo.canonical.target_invalid';
        }
        if ($errors === [] && (new Canonicals($context))->count() >= Canonicals::MAX) {
            $errors['page'] = 'advanced-seo.canonical.full';
        }
        if ($errors !== [] || $source === null) {
            return $errors;
        }
        $context->database()->table('canonicals')->insert(['item' => $source, 'target_item' => $targetItem, 'target_url' => $targetUrl, 'created_at' => $context->clock()->now()]);
        $context->audit()->record('canonical_added', 'content', $source, ['target' => $targetUrl ?? $targetItem]);
        self::changed($context, $source);

        return [];
    }

    /** An absolute https address with a host, without spaces or control characters, at most 2,000 characters. */
    public static function isHttpsUrl(string $url): bool
    {
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7f]/', $url) === 1 || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '';
    }

    /**
     * The audit is brought up to date for the page, and the page cache is
     * emptied (a settings change does so) so pages and sitemaps show the change.
     */
    private static function changed(PluginContext $context, string $item): void
    {
        (new Auditor($context))->refresh($item);
        $revision = $context->settings()->get('canonical_revision');
        $context->settings()->save(['canonical_revision' => (is_int($revision) ? $revision : 0) + 1]);
    }

    /**
     * @return list<array{item: string, title: string, path: ?string, target: string, target_title: ?string, live: bool}>
     */
    private function rows(PluginContext $context): array
    {
        $canonicals = new Canonicals($context);
        $rows = [];
        foreach ($canonicals->all() as $mapping) {
            $source = $context->content()->live($mapping['item']);
            $target = $mapping['target_item'] === null ? null : $context->content()->live($mapping['target_item']);
            $rows[] = [
                'item' => $mapping['item'],
                'title' => is_string($source['title'] ?? null) ? $source['title'] : $mapping['item'],
                'path' => is_string($source['path'] ?? null) ? $source['path'] : null,
                'target' => $mapping['target_url'] ?? (is_string($target['path'] ?? null) ? $target['path'] : ''),
                'target_title' => is_string($target['title'] ?? null) ? $target['title'] : null,
                'live' => $source !== null && $canonicals->address($mapping) !== null,
            ];
        }

        return $rows;
    }
}
