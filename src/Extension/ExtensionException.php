<?php

declare(strict_types=1);

namespace Cms\Extension;

/**
 * A lifecycle step that was refused or failed. The message key (under
 * `extensions.error.*`) and its parameters are translated by the admin
 * screens and printed by the console.
 *
 * @internal
 */
final class ExtensionException extends \RuntimeException
{
    /**
     * @param array<string, string> $params
     */
    public function __construct(public readonly string $key, public readonly array $params = [], ?\Throwable $previous = null)
    {
        $detail = $params === [] ? '' : ' (' . implode(', ', array_map(static fn(string $k, string $v): string => $k . ': ' . $v, array_keys($params), $params)) . ')';

        parent::__construct($key . $detail, 0, $previous);
    }
}
