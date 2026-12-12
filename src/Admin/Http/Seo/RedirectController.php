<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Seo;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;
use Cms\Seo\Redirect\Redirect;
use Cms\Seo\Redirect\RedirectRepository;
use Cms\Seo\Redirect\RedirectService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The redirects manager (ADR-028): list, search, create, edit and delete.
 */
final readonly class RedirectController
{
    public function __construct(
        private AdminPage $page,
        private RedirectService $redirects,
        private RedirectRepository $repository,
        private RouteResolver $resolver,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $search = mb_substr($this->page->query($request, 'q'), 0, 200);
        $pagination = $this->page->pagination($request, $this->repository->count($search), ['q' => $search]);
        $rows = [];
        foreach ($this->repository->search($search, $pagination['limit'], $pagination['offset']) as $redirect) {
            $rows[] = ['redirect' => $redirect, 'shadows' => $this->shadowsContent($redirect)];
        }

        return $this->page->render($request, 'admin/redirects/index.html.twig', [
            'page_title' => 'redirects.title',
            'rows' => $rows,
            'search' => $search,
            'pagination' => $pagination,
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, ['source' => $this->page->query($request, 'source'), 'target' => '', 'status' => '301']);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = $this->posted($request);
        try {
            $this->redirects->create($values);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'redirects.created');

        return $this->page->redirect($request, '/admin/redirects');
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $redirect = $this->find($request);

        return $this->form($request, $redirect, ['source' => $redirect->source, 'target' => $redirect->target ?? '', 'status' => (string) $redirect->status]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $redirect = $this->find($request);
        $values = $this->posted($request);
        try {
            $this->redirects->update($redirect->uuid, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $redirect, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'redirects.updated');

        return $this->page->redirect($request, '/admin/redirects');
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $redirect = $this->find($request);
        $this->redirects->delete($redirect->uuid);
        $this->page->flash($request, 'success', 'redirects.deleted');

        return $this->page->redirect($request, '/admin/redirects');
    }

    private function find(ServerRequestInterface $request): Redirect
    {
        try {
            return $this->redirects->require($this->page->parameter($request, 'uuid'));
        } catch (ValidationException) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * @return array{source: string, target: string, status: string}
     */
    private function posted(ServerRequestInterface $request): array
    {
        return [
            'source' => $this->page->input($request, 'source'),
            'target' => $this->page->input($request, 'target'),
            'status' => $this->page->input($request, 'status'),
        ];
    }

    /** Whether the source is still the address of something on the site, which the redirect hides. */
    private function shadowsContent(Redirect $redirect): bool
    {
        $kind = $this->resolver->resolve($redirect->source)->kind;

        return $kind !== Resolution::NOT_FOUND && $kind !== Resolution::REDIRECT;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?Redirect $redirect, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $statuses = [];
        foreach (Redirect::STATUS_CODES as $code) {
            $statuses[] = ['value' => (string) $code, 'label' => 'redirects.status.' . $code];
        }

        return $this->page->render($request, 'admin/redirects/form.html.twig', [
            'page_title' => $redirect === null ? 'redirects.new' : 'redirects.edit',
            'redirect' => $redirect,
            'values' => $values,
            'errors' => $errors,
            'statuses' => $statuses,
            'breadcrumbs' => [
                ['label' => $this->translator->translate('redirects.title', [], $locale), 'path' => '/admin/redirects'],
                ['label' => $this->translator->translate($redirect === null ? 'redirects.new' : 'redirects.edit', [], $locale), 'path' => ''],
            ],
        ], $status);
    }
}
