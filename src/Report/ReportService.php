<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Content\ContentPermissions;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Contracts\Validation\ValidationException;
use Cms\Report\Export\CsvWriter;
use Psr\Clock\ClockInterface;

/**
 * Runs reports and exports their tables (ADR-036). Running checks the
 * report's permission; exporting also checks its export permission and is
 * audited. The browser's export limit is the caller's; the console passes
 * none.
 */
final readonly class ReportService
{
    public const int BROWSER_LIMIT = 100_000;
    public const array FORMATS = ['csv', 'jsonl'];
    private const int CHUNK = 65536;

    public function __construct(
        private ReportRegistry $registry,
        private FilterParser $filters,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, string> $input
     *
     * @return array{definition: ReportDefinition, report: ReportInterface, result: ReportResult, values: array<string, string>, errors: array<string, string>}
     */
    public function run(string $key, array $input, string $locale): array
    {
        $definition = $this->registry->definition($key) ?? throw new ReportNotFound($key);
        $this->authorizer->authorize($definition->permission);
        $report = $this->registry->report($definition) ?? throw new ReportNotFound($key);
        $parsed = $this->filters->parse($input, $report->filters(), $locale, $this->authorizer->isAllowed(ContentPermissions::VIEW));

        return [
            'definition' => $definition,
            'report' => $report,
            'result' => $report->run($parsed['query']),
            'values' => $parsed['values'],
            'errors' => $parsed['errors'],
        ];
    }

    /**
     * @param array<string, string> $input
     *
     * @return array{filename: string, content_type: string, rows: int, chunks: \Generator<int, string>}
     *
     * @throws ExportTooLarge when $limit is given and the table has more rows
     */
    public function export(string $key, string $table, string $format, array $input, string $locale, ?int $limit): array
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw ValidationException::single('format', 'reports.error.choice');
        }
        $run = $this->run($key, $input, $locale);
        $definition = $run['definition'];
        if ($definition->exportPermission !== null) {
            $this->authorizer->authorize($definition->exportPermission);
        }
        if ($run['errors'] !== []) {
            throw new ValidationException($run['errors']);
        }
        $found = $run['result']->table($table) ?? throw new ReportNotFound($key . '/' . $table);
        $rows = $found->rows->count();
        if ($limit !== null && $rows > $limit) {
            throw new ExportTooLarge($rows, $limit);
        }
        $this->audit->record('report.exported', 'report', $key, ['table' => $table, 'format' => $format, 'rows' => $rows, 'filters' => $run['values']]);

        return [
            'filename' => sprintf('%s-%s-%s.%s', $key, $table, $this->clock->now()->format('Ymd-His'), $format),
            'content_type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/x-ndjson; charset=UTF-8',
            'rows' => $rows,
            'chunks' => $format === 'csv' ? $this->csv($found, $locale) : $this->jsonLines($found),
        ];
    }

    /**
     * @return \Generator<int, string>
     */
    private function csv(ReportTable $table, string $locale): \Generator
    {
        $keys = array_map(static fn(ReportColumn $c): string => $c->key, $table->columns);
        $buffer = CsvWriter::BOM . CsvWriter::line(array_map(fn(ReportColumn $c): string => $this->translator->translate($c->label, [], $locale), $table->columns));
        foreach ($table->rows->all() as $row) {
            $buffer .= CsvWriter::line(array_map(static fn(string $k): string|int|float|bool|null => $row[$k] ?? null, $keys));
            if (strlen($buffer) >= self::CHUNK) {
                yield $buffer;
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }

    /**
     * @return \Generator<int, string>
     */
    private function jsonLines(ReportTable $table): \Generator
    {
        $keys = array_map(static fn(ReportColumn $c): string => $c->key, $table->columns);
        $buffer = '';
        foreach ($table->rows->all() as $row) {
            $line = [];
            foreach ($keys as $k) {
                $line[$k] = $row[$k] ?? null;
            }
            $buffer .= json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (strlen($buffer) >= self::CHUNK) {
                yield $buffer;
                $buffer = '';
            }
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }
}
