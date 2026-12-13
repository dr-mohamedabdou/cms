<?php

declare(strict_types=1);

namespace Cms\Admin\Content;

use Cms\Content\Pattern\PatternLibrary;

/**
 * The editor button that inserts a block pattern (ADR-032): `op` is
 * "pattern:{path}" and `add_pattern[{path}]` names the pattern. The pattern's
 * blocks are appended as a copy, as form values, without saving. A pattern
 * that is unknown, not allowed there or not allowed for this user is refused.
 *
 * @internal
 */
final readonly class PatternInsertion
{
    public function __construct(
        private PatternLibrary $patterns,
        private EditorOperation $operations,
        private FormValues $formValues,
    ) {}

    public static function isPatternOp(string $op): bool
    {
        return str_starts_with($op, 'pattern:');
    }

    /**
     * @param array<mixed> $blocks submitted blocks
     * @param array<mixed> $addPatterns submitted add_pattern[path] selections
     *
     * @return array{blocks: array<mixed>, focus: string, refused: bool}
     */
    public function apply(string $op, array $blocks, array $addPatterns, string $language, \DateTimeZone $timezone): array
    {
        $path = substr($op, strlen('pattern:'));
        $id = $addPatterns[$path] ?? null;
        $parent = $this->operations->parentAt($blocks, $path);
        $pattern = is_string($id) && $parent !== false ? $this->patterns->find($id, $language, $parent) : null;
        $result = $pattern === null ? null : $this->operations->append($blocks, $path, $this->formValues->blocks($pattern->blocks, $timezone));
        if ($result === null) {
            return ['blocks' => $blocks, 'focus' => 'add-pattern-' . str_replace('.', '-', $path), 'refused' => true];
        }

        return $result + ['refused' => false];
    }
}
