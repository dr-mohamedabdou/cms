<?php

declare(strict_types=1);

namespace CmsForms\Admin;

use Cms\Extension\Api\PluginContext;
use CmsForms\FormRepository;
use CmsForms\FormSchema;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * @phpstan-import-type Form from FormRepository
 *
 * The form list and the builder (permission forms.manage).
 *
 * The builder works without JavaScript: every button posts the whole
 * definition with an "op" (save, add, up:i, down:i, remove:i). Only "save"
 * stores it; the others show the changed definition again, unsaved.
 */
final class FormsPage
{
    private const string BASE = '/admin/ext/forms';

    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $forms = (new FormRepository($context))->all();

        return $context->http()->admin($request, '@forms/admin/index.html.twig', [
            'forms' => $forms,
            'can_read' => $context->users()->can('forms.submissions'),
        ]);
    }

    public function create(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $languages = $context->site()->languages;
        $title = '';
        $language = $context->site()->defaultLanguage;
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $title = trim($http->input($request, 'title'));
            $language = $http->input($request, 'language');
            if ($title === '' || mb_strlen($title) > 191) {
                $errors['title'] = 'forms.error.title';
            }
            if (!in_array($language, $languages, true)) {
                $errors['language'] = 'forms.error.language';
            }
            if ($errors === []) {
                $uuid = (new FormRepository($context))->create($title, $language, null, [], FormSchema::defaultSettings());
                $context->audit()->record('form_created', 'form', $uuid, ['language' => $language]);
                $http->flash($request, 'success', 'forms.created');

                return $http->redirect($request, self::BASE . '/' . $uuid);
            }
        }

        return $http->admin($request, '@forms/admin/create.html.twig', [
            'title' => $title,
            'language' => $language,
            'languages' => $languages,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }

    public function edit(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        if ($request->getMethod() !== 'POST') {
            return $this->builder($request, $context, $form, [], null);
        }

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $form['title'] = trim($http->input($request, 'title'));
        $form['status'] = $http->input($request, 'status') === 'closed' ? 'closed' : 'open';
        $form['fields'] = FormSchema::fromInput($body['fields'] ?? null);
        $settings = $body['settings'] ?? null;
        $form['settings'] = FormSchema::settingsFromInput(is_array($settings) ? $settings : []);
        $fields = $form['fields'];

        $op = $http->input($request, 'op');
        if ($op === 'save') {
            $errors = FormSchema::errors($form['title'], $fields, $form['settings']);
            if ($errors !== []) {
                return $this->builder($request, $context, $form, $errors, null, 422);
            }
            $repository->save($form['id'], $form['title'], $form['status'], $fields, $form['settings']);
            $context->audit()->record('form_saved', 'form', $form['uuid'], ['fields' => count($fields), 'status' => $form['status']]);
            $http->flash($request, 'success', 'forms.saved');

            return $http->redirect($request, self::BASE . '/' . $form['uuid']);
        }

        $notice = null;
        $focus = null;
        if ($op === 'add') {
            if (count($fields) < FormSchema::MAX_FIELDS) {
                $fields[] = FormSchema::newField($http->input($request, 'add_type'), $fields);
                $focus = count($fields) - 1;
                $notice = 'forms.notice.added';
            } else {
                $notice = 'forms.error.too_many_fields';
            }
        } elseif (preg_match('/^(up|down|remove):(\d{1,2})$/D', $op, $match) === 1 && isset($fields[(int) $match[2]])) {
            $i = (int) $match[2];
            if ($match[1] === 'remove') {
                array_splice($fields, $i, 1);
                $notice = 'forms.notice.removed';
                $focus = $fields === [] ? null : min($i, count($fields) - 1);
            } else {
                $j = $match[1] === 'up' ? $i - 1 : $i + 1;
                if (isset($fields[$j])) {
                    [$fields[$i], $fields[$j]] = [$fields[$j], $fields[$i]];
                    $notice = 'forms.notice.moved';
                    $focus = $j;
                }
            }
        }
        $form['fields'] = $fields;

        return $this->builder($request, $context, $form, [], $notice, 200, $focus);
    }

    public function translate(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        $group = $form['group'];
        $language = $http->input($request, 'language');
        if (!in_array($language, $context->site()->languages, true) || isset($repository->translations($group)[$language])) {
            $http->flash($request, 'danger', 'forms.error.language');

            return $http->redirect($request, self::BASE . '/' . $form['uuid']);
        }
        $uuid = $repository->create($form['title'], $language, $group, $form['fields'], $form['settings']);
        $context->audit()->record('form_translated', 'form', $uuid, ['from' => $form['uuid'], 'language' => $language]);
        $http->flash($request, 'success', 'forms.translated');

        return $http->redirect($request, self::BASE . '/' . $uuid);
    }

    public function delete(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        $id = $form['id'];
        $count = $repository->countSubmissions($id);
        if ($request->getMethod() === 'POST') {
            if ($count > 0) {
                $http->flash($request, 'danger', 'forms.error.has_submissions');

                return $http->redirect($request, self::BASE . '/' . $form['uuid'] . '/delete');
            }
            $repository->delete($id);
            $context->audit()->record('form_deleted', 'form', $form['uuid'], ['title' => $form['title'], 'language' => $form['language']]);
            $http->flash($request, 'success', 'forms.deleted');

            return $http->redirect($request, self::BASE);
        }

        return $http->admin($request, '@forms/admin/delete.html.twig', ['form' => $form, 'count' => $count]);
    }

    /**
     * @param Form $form
     * @param array<string, string> $errors
     */
    private function builder(ServerRequestInterface $request, PluginContext $context, array $form, array $errors, ?string $notice, int $status = 200, ?int $focus = null): ResponseInterface
    {
        $repository = new FormRepository($context);
        $group = $form['group'];
        $translations = $repository->translations($group);
        $missing = array_values(array_filter($context->site()->languages, static fn(string $code): bool => !isset($translations[$code])));
        $fields = $form['fields'];
        $emails = array_values(array_filter($fields, static fn(array $f): bool => ($f['type'] ?? null) === 'email'));

        return $context->http()->admin($request, '@forms/admin/builder.html.twig', [
            'form' => $form,
            'errors' => $errors,
            'notice' => $notice,
            'focus' => $focus,
            'types' => FormSchema::TYPES,
            'choice_types' => FormSchema::CHOICE_TYPES,
            'length_types' => FormSchema::LENGTH_TYPES,
            'autocomplete_types' => FormSchema::AUTOCOMPLETE_TYPES,
            'autocomplete' => FormSchema::AUTOCOMPLETE,
            'max_fields' => FormSchema::MAX_FIELDS,
            'email_fields' => $emails,
            'translations' => $translations,
            'missing_languages' => $missing,
            'submissions' => $repository->countSubmissions($form['id']),
            'can_read' => $context->users()->can('forms.submissions'),
        ], $status);
    }

    private function missing(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $context->http()->admin($request, '@forms/admin/missing.html.twig', [], 404);
    }
}
