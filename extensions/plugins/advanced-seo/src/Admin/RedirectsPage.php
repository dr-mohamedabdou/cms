<?php

declare(strict_types=1);

namespace CmsAdvancedSeo\Admin;

use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Redirect import and export (ADR-041), at /admin/ext/advanced-seo/redirects.
 * Export writes every redirect as CSV (source,target,status). Import reads
 * a CSV of up to MAX_ROWS rows and creates each redirect through the core
 * redirects manager, all or none: if any row is refused, none is kept.
 */
final class RedirectsPage
{
    public const string PATH = '/admin/ext/advanced-seo/redirects';
    public const int MAX_ROWS = 1000;
    /** Refusals listed for one file; the rest are not reported. */
    public const int MAX_ERRORS = 50;
    public const int MAX_BYTES = 524_288;
    private const array HEADER = ['source', 'target', 'status'];

    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $errors = [];
        if ($request->getMethod() === 'POST') {
            $file = $request->getUploadedFiles()['file'] ?? null;
            [$rows, $errors] = $this->read($file instanceof UploadedFileInterface ? $file : null);
            if ($errors === []) {
                $errors = $this->import($context, $rows);
            }
            if ($errors === []) {
                $http->flash($request, 'success', 'advanced-seo.import.done');

                return $http->redirect($request, self::PATH);
            }
        }

        return $http->admin($request, '@advanced-seo/admin/redirects.html.twig', [
            'page_title' => 'advanced-seo.redirects.title',
            'errors' => $errors,
            'total' => $context->redirects()->list(0, 1)['total'],
            'max_rows' => self::MAX_ROWS,
        ], $errors === [] ? 200 : 422);
    }

    public function export(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('No temporary stream for the export.');
        }
        fputcsv($stream, self::HEADER, ',', '"', '');
        $offset = 0;
        do {
            $page = $context->redirects()->list($offset, 500);
            foreach ($page['items'] as $redirect) {
                fputcsv($stream, [$redirect['source'], $redirect['target'] ?? '', (string) $redirect['status']], ',', '"', '');
            }
            $offset += 500;
        } while ($offset < $page['total'] && $page['items'] !== []);
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        $context->audit()->record('redirects_exported', null, null, ['count' => $page['total']]);

        return $context->http()->download('redirects-' . $context->clock()->now()->format('Y-m-d') . '.csv', 'text/csv; charset=utf-8', $csv);
    }

    /**
     * Reads and checks the file: UTF-8, the header row, three fields a row,
     * a known status, each source once.
     *
     * @return array{0: list<array{line: int, source: string, target: string, status: int}>, 1: list<array{line: int, message: string}>}
     */
    private function read(?UploadedFileInterface $file): array
    {
        if ($file === null || $file->getError() !== UPLOAD_ERR_OK) {
            return [[], [['line' => 0, 'message' => 'advanced-seo.import.no_file']]];
        }
        if (($file->getSize() ?? self::MAX_BYTES + 1) > self::MAX_BYTES) {
            return [[], [['line' => 0, 'message' => 'advanced-seo.import.too_large']]];
        }
        $text = (string) $file->getStream();
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [[], [['line' => 0, 'message' => 'advanced-seo.import.encoding']]];
        }
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('No temporary stream for the import.');
        }
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        $errors = [];
        $sources = [];
        $line = 0;
        $data = 0;
        while (($fields = fgetcsv($stream, 0, ',', '"', '')) !== false && count($errors) < self::MAX_ERRORS) {
            $line++;
            $fields = array_map(static fn(?string $field): string => trim((string) $field), $fields);
            if ($fields === [''] || $fields === []) {
                continue;
            }
            if ($line === 1) {
                if (array_map('strtolower', $fields) !== self::HEADER) {
                    $errors[] = ['line' => 1, 'message' => 'advanced-seo.import.header'];
                    break;
                }
                continue;
            }
            if (++$data > self::MAX_ROWS) {
                $errors[] = ['line' => $line, 'message' => 'advanced-seo.import.too_many'];
                break;
            }
            if (count($fields) !== 3) {
                $errors[] = ['line' => $line, 'message' => 'advanced-seo.import.fields'];
                continue;
            }
            [$source, $target, $status] = $fields;
            if (preg_match('/^(301|302|307|308|410)$/D', $status) !== 1) {
                $errors[] = ['line' => $line, 'message' => 'validation.redirect.status'];
                continue;
            }
            $key = rtrim(rawurldecode($source), '/');
            if (isset($sources[$key])) {
                $errors[] = ['line' => $line, 'message' => 'advanced-seo.import.repeated'];
                continue;
            }
            $sources[$key] = true;
            $rows[] = ['line' => $line, 'source' => $source, 'target' => $target, 'status' => (int) $status];
        }
        fclose($stream);
        if ($errors === [] && $rows === []) {
            $errors[] = ['line' => 0, 'message' => 'advanced-seo.import.empty'];
        }

        return [$rows, $errors];
    }

    /**
     * Creates every row through the core's all-or-nothing batch: when any
     * row is refused, nothing is stored or audited.
     *
     * @param list<array{line: int, source: string, target: string, status: int}> $rows
     *
     * @return list<array{line: int, message: string}>
     */
    private function import(PluginContext $context, array $rows): array
    {
        try {
            $context->redirects()->createMany(array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['status'] === 410 ? null : $row['target'], 'status' => $row['status']], $rows));
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors as $key => $message) {
                $index = (int) strtok($key, '.');
                $error = ['line' => $rows[$index]['line'] ?? 0, 'message' => $message];
                if (!in_array($error, $errors, true)) {
                    $errors[] = $error;
                }
            }

            return $errors;
        }
        $context->audit()->record('redirects_imported', null, null, ['count' => count($rows)]);

        return [];
    }
}
