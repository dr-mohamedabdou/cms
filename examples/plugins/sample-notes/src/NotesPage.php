<?php

declare(strict_types=1);

namespace SampleNotes;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** The admin page: lists the notes and adds one. */
final class NotesPage
{
    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        if ($request->getMethod() === 'POST') {
            $title = trim($http->input($request, 'title'));
            if ($title === '' || mb_strlen($title) > 191) {
                $http->flash($request, 'danger', 'sample-notes.invalid');
            } else {
                $context->database()->table('notes')->insert(['title' => $title, 'created_at' => $context->clock()->now()]);
                $context->audit()->record('note_added', 'note', null, ['title' => $title]);
                $http->flash($request, 'success', 'sample-notes.added');
            }

            return $http->redirect($request, '/admin/ext/sample-notes');
        }

        return $http->admin($request, '@sample-notes/notes.html.twig', [
            'page_title' => 'sample-notes.menu',
            'notes' => $context->database()->table('notes')->orderBy('id', 'desc')->limit(50)->get(),
        ]);
    }
}
