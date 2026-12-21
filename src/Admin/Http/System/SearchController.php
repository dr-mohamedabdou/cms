<?php

declare(strict_types=1);

namespace Cms\Admin\Http\System;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Json;
use Cms\Contracts\Validation\ValidationException;
use Cms\Search\BackendRegistry;
use Cms\Search\Rebuilder;
use Cms\Search\SearchState;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Search (ADR-034): the state of the index, a rebuild and the
 * backend that answers visitors.
 */
final readonly class SearchController
{
    public const string PATH = '/admin/system/search';

    public function __construct(
        private AdminPage $page,
        private SearchState $state,
        private BackendRegistry $backends,
        private Rebuilder $rebuilder,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->show($request, ['backend' => $this->backends->selected()->key()], []);
    }

    public function rebuild(ServerRequestInterface $request): ResponseInterface
    {
        $this->page->flash($request, 'success', $this->rebuilder->request() ? 'search.admin.rebuild_queued' : 'search.admin.rebuild_pending');

        return $this->page->redirect($request, self::PATH);
    }

    public function backend(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $key = $this->page->input($request, 'backend');
        try {
            $changed = $this->rebuilder->choose($key);
        } catch (ValidationException $e) {
            return $this->show($request, ['backend' => $key], $e->errors, 422);
        }
        $this->page->flash($request, 'success', $changed ? 'search.admin.backend_chosen' : 'search.admin.backend_unchanged');

        return $this->page->redirect($request, self::PATH);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function show(ServerRequestInterface $request, array $values, array $errors, int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $options = [];
        foreach ($this->backends->all() as $key => $backend) {
            $options[] = ['value' => $key, 'label' => $backend === $this->backends->database() ? null : Json::pick($backend->label(), $locale, $key)];
        }

        return $this->page->render($request, 'admin/system/search.html.twig', [
            'page_title' => 'search.admin.title',
            'state' => $this->state->get(),
            'pending' => $this->rebuilder->pending(),
            'selected' => $this->backends->selected()->key(),
            'options' => $options,
            'values' => $values,
            'errors' => $errors,
        ], $status);
    }
}
