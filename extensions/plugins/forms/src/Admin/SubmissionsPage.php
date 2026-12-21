<?php

declare(strict_types=1);

namespace CmsForms\Admin;

use Cms\Extension\Api\PluginContext;
use CmsForms\Csv;
use CmsForms\FormRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Stored submissions (permission forms.submissions, which is dangerous:
 * submissions hold personal data). Reading one, exporting and deleting are
 * audited; the audit names the form and counts, never the values.
 */
final class SubmissionsPage
{
    private const string BASE = '/admin/ext/forms';
    private const int PER_PAGE = 25;

    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        $id = $form['id'];
        $total = $repository->countSubmissions($id);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = $http->input($request, 'page');
        $page = preg_match('/^[1-9]\d{0,5}$/D', $page) === 1 ? min((int) $page, $pages) : 1;
        $submissions = $repository->submissions($id, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $fields = $form['fields'];
        $columns = array_slice(array_values(array_filter($fields, static fn(array $f): bool => ($f['type'] ?? null) !== 'paragraph')), 0, 3);
        $rows = [];
        foreach ($submissions as $submission) {
            $cells = [];
            foreach ($columns as $column) {
                $key = is_string($column['key'] ?? null) ? $column['key'] : '';
                $cells[] = mb_strimwidth(Csv::text($submission['data'][$key] ?? ''), 0, 80, '…');
            }
            $rows[] = ['uuid' => $submission['uuid'], 'time' => self::time($submission['created_at']), 'language' => $submission['language'], 'cells' => $cells];
        }

        return $http->admin($request, '@forms/admin/submissions.html.twig', [
            'form' => $form,
            'columns' => $columns,
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    public function show(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        $submission = $form === null ? null : $repository->findSubmission($form['id'], $http->parameter($request, 'submission'));
        if ($form === null || $submission === null) {
            return $this->missing($request, $context);
        }
        $context->audit()->record('submission_viewed', 'form', $form['uuid'], ['submission' => $submission['uuid']]);
        $fields = $form['fields'];
        $values = [];
        $known = [];
        foreach ($fields as $field) {
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if (($field['type'] ?? null) === 'paragraph' || $key === '') {
                continue;
            }
            $known[$key] = true;
            $values[] = ['label' => $field['label'] ?? $key, 'type' => $field['type'] ?? '', 'value' => $submission['data'][$key] ?? null];
        }
        // Values of fields removed since the submission still show, under their key.
        foreach ($submission['data'] as $key => $value) {
            if (!isset($known[$key])) {
                $values[] = ['label' => $key, 'type' => 'text', 'value' => $value];
            }
        }

        return $http->admin($request, '@forms/admin/submission.html.twig', ['form' => $form, 'submission' => $submission, 'time' => self::time($submission['created_at']), 'values' => $values]);
    }

    public function remove(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        $id = $form['id'];
        $uuid = $http->parameter($request, 'submission');
        if ($repository->findSubmission($id, $uuid) === null) {
            return $this->missing($request, $context);
        }
        $repository->deleteSubmission($id, $uuid);
        $context->audit()->record('submission_deleted', 'form', $form['uuid'], ['submission' => $uuid]);
        $http->flash($request, 'success', 'forms.submission_deleted');

        return $http->redirect($request, self::BASE . '/' . $form['uuid'] . '/submissions');
    }

    public function clear(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        if ($http->input($request, 'confirm') !== '1') {
            $http->flash($request, 'danger', 'forms.error.confirm');

            return $http->redirect($request, self::BASE . '/' . $form['uuid'] . '/submissions');
        }
        $id = $form['id'];
        $count = $repository->deleteSubmissions($id);
        $context->audit()->record('submissions_deleted', 'form', $form['uuid'], ['count' => $count]);
        $http->flash($request, 'success', 'forms.submissions_deleted');

        return $http->redirect($request, self::BASE . '/' . $form['uuid'] . '/submissions');
    }

    public function export(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $repository = new FormRepository($context);
        $form = $repository->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $this->missing($request, $context);
        }
        $id = $form['id'];
        $submissions = $repository->submissions($id, 0, FormRepository::EXPORT_LIMIT);
        $fields = $form['fields'];
        $csv = Csv::write(Csv::rows($fields, $submissions, [
            'time' => $context->translate('forms.csv.time'),
            'language' => $context->translate('forms.csv.language'),
        ]));
        $context->audit()->record('submissions_exported', 'form', $form['uuid'], ['count' => count($submissions)]);
        $date = $context->clock()->now()->format('Y-m-d');

        return $http->download('form-' . substr($form['uuid'], 0, 8) . '-' . $date . '.csv', 'text/csv; charset=utf-8', $csv);
    }

    /** A stored UTC time; the admin shows it in the site's time zone. */
    private static function time(string $value): ?\DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private function missing(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $context->http()->admin($request, '@forms/admin/missing.html.twig', [], 404);
    }
}
