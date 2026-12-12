<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Seo;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaRepository;
use Cms\Seo\SeoSettings;
use Cms\Seo\SeoSettingsService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Site SEO settings (ADR-028): organization details for structured data,
 * the default social image, search engine visibility and robots.txt lines.
 */
final readonly class SeoSettingsController
{
    public function __construct(
        private AdminPage $page,
        private SeoSettingsService $settings,
        private MediaRepository $media,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $site = $this->settings->current();

        return $this->form($request, [
            'organization_name' => $site->organizationName,
            'organization_type' => $site->organizationType,
            'organization_logo' => $site->organizationLogo,
            'profiles' => implode("\n", $site->profiles),
            'default_image' => $site->defaultImage,
            'discourage_indexing' => $site->discourageIndexing ? '1' : '',
            'robots_extra' => $site->robotsExtra,
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $values = [];
        foreach (['organization_name', 'organization_type', 'organization_logo', 'profiles', 'default_image', 'robots_extra'] as $key) {
            $values[$key] = $this->page->input($request, $key);
        }
        $values['discourage_indexing'] = $this->page->input($request, 'discourage_indexing') === '1' ? '1' : '';
        try {
            $this->settings->save($values);
        } catch (ValidationException $e) {
            return $this->form($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'seo.saved');

        return $this->page->redirect($request, '/admin/settings/seo');
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $chips = [];
        foreach (['organization_logo', 'default_image'] as $key) {
            $chips[$key] = [];
            if ($values[$key] !== '') {
                foreach ($this->media->findMany([$values[$key]]) as $item) {
                    $chips[$key][] = ['title' => $item->title($locale, $item->originalName)];
                }
            }
        }
        $types = [];
        foreach (SeoSettings::ORGANIZATION_TYPES as $type) {
            $types[] = ['value' => $type, 'label' => 'seo.organization_type.' . $type];
        }

        return $this->page->render($request, 'admin/settings/seo.html.twig', [
            'page_title' => 'seo.title',
            'values' => $values,
            'errors' => $errors,
            'organization_types' => $types,
            'media' => $chips,
            'max_profiles' => SeoSettings::MAX_PROFILES,
        ], $status);
    }
}
