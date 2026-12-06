<?php

declare(strict_types=1);

namespace Cms\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Removes secrets from log context and extra data (SECURITY.md §3).
 */
final class RedactionProcessor implements ProcessorInterface
{
    public const string REDACTED = '[REDACTED]';

    private const string SENSITIVE_KEY = '/(pass(word|wd|phrase)?|secret|token|authorization|cookie|credential|(^|[_-])key$|^key$|private[_-]?key|api[_-]?key)/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            context: self::redact($record->context),
            extra: self::redact($record->extra),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    public static function redact(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value) && $depth < 10) {
                $data[$key] = self::redact($value, $depth + 1);
            }
        }

        return $data;
    }
}
