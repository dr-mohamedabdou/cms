<?php

declare(strict_types=1);

namespace Cms\Admin\Http\StarterPack;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\ExtensionException;
use Cms\StarterPack\StarterPackService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Starter packs (`extensions.manage`, ADR-029): the packs on disk,
 * applying one (once, with a warning when the site has content) and moving
 * a pack's sample content to the trash. Actions ask for the password again.
 */
final readonly class StarterPackController
{
    private const string PATH = '/admin/starter-packs';

    public function __construct(
        private AdminPage $page,
        private StarterPackService $packs,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $list = [];
        foreach ($this->packs->packs() as $entry) {
            $pack = $entry['pack'];
            $error = $entry['error'];
            $list[] = [
                'slug' => $entry['slug'],
                'name' => $pack?->nameIn($locale) ?? $entry['slug'],
                'description' => $pack?->descriptionIn($locale) ?? '',
                'version' => $pack->version ?? '',
                'languages' => $pack->languages ?? [],
                'theme' => $pack->theme['slug'] ?? '',
                'plugins' => $pack->recommendedPlugins ?? [],
                'has_samples' => $pack !== null && $pack->samples !== [],
                'error' => $error === null ? null : $this->translator->translate($error->key, $error->params, $locale),
                'applied_at' => $entry['record']?->installedAt,
                'samples' => $entry['samples'],
            ];
        }

        return $this->page->render($request, 'admin/starter-packs/index.html.twig', [
            'page_title' => 'packs.title',
            'packs' => $list,
            'pending' => $this->packs->pending(),
            'has_content' => $this->packs->siteHasContent(),
        ]);
    }

    public function apply(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $redirect;
        }
        $slug = $this->page->parameter($request, 'pack');
        try {
            $report = $this->packs->apply($slug, $this->page->input($request, 'sample') === '1');
            $this->page->flash($request, 'success', 'packs.applied', ['pack' => $slug]);
            foreach ($report->notes as $note) {
                $this->page->flash($request, 'warning', $note['key'], $note['params']);
            }
        } catch (ExtensionException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->params + ['pack' => $slug]);
        } catch (ValidationException $e) {
            $field = (string) array_key_first($e->errors);
            $this->page->flash($request, 'danger', 'packs.error.invalid_value', ['pack' => $slug, 'field' => $field]);
        }

        return $this->page->redirect($request, self::PATH);
    }

    public function removeSamples(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $redirect;
        }
        $slug = $this->page->parameter($request, 'pack');
        try {
            $count = $this->packs->removeSamples($slug);
            $this->page->flash($request, 'success', 'packs.samples_removed', ['count' => $count]);
        } catch (ExtensionException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->params + ['pack' => $slug]);
        }

        return $this->page->redirect($request, self::PATH);
    }

    public function dismiss(ServerRequestInterface $request): ResponseInterface
    {
        $this->packs->dismissPending();
        $this->page->flash($request, 'success', 'packs.pending.dismissed');

        return $this->page->redirect($request, self::PATH);
    }
}
