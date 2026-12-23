<?php

declare(strict_types=1);

namespace Cms\Contracts\Validation;

/**
 * Input failed validation. Errors map a field name to a translation key
 * (or a plain message) so each UI can present them in the user's language.
 */
final class ValidationException extends \InvalidArgumentException
{
    /**
     * @param array<string, string> $errors field => message key
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Validation failed: ' . implode(', ', array_map(
            static fn(string $field, string $error): string => $field . ' (' . $error . ')',
            array_keys($errors),
            $errors,
        )));
    }

    /** An exception with one error on one field. */
    public static function single(string $field, string $error): self
    {
        return new self([$field => $error]);
    }
}
