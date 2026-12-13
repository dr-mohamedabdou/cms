<?php

declare(strict_types=1);

namespace Cms\Content\Block;

/**
 * A core block type that rewrites its attributes after they are validated,
 * before they are stored: the `html` block sanitizes its HTML (ADR-032).
 *
 * @internal
 */
interface AttributeNormalizerInterface
{
    /**
     * @param array<string, mixed> $attrs validated attributes
     *
     * @return array{attrs: array<string, mixed>, errors: array<string, string>} attribute key => translation key
     */
    public function normalizeAttributes(array $attrs): array;
}
