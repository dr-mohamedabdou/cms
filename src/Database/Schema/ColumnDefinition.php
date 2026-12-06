<?php

declare(strict_types=1);

namespace Cms\Database\Schema;

use Cms\Database\Identifier;

final class ColumnDefinition
{
    private bool $nullable = false;

    private bool $hasDefault = false;

    private string|int|float|bool|null $default = null;

    private bool $defaultIsExpression = false;

    private bool $unsigned = false;

    private bool $autoIncrement = false;

    private ?string $comment = null;

    private ?string $after = null;

    public function __construct(
        public readonly string $name,
        public readonly string $type,
    ) {
        Identifier::assertValid($name);
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function default(string|int|float|bool|null $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        $this->defaultIsExpression = false;

        return $this;
    }

    /**
     * Default as an SQL expression; only a fixed allow-list is accepted.
     */
    public function defaultExpression(string $expression): self
    {
        if (preg_match('/^CURRENT_TIMESTAMP(\([0-6]\))?$/D', $expression) !== 1) {
            throw new \InvalidArgumentException('Unsupported default expression.');
        }
        $this->hasDefault = true;
        $this->default = $expression;
        $this->defaultIsExpression = true;

        return $this;
    }

    public function unsigned(): self
    {
        $this->unsigned = true;

        return $this;
    }

    public function autoIncrement(): self
    {
        $this->autoIncrement = true;

        return $this;
    }

    public function comment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    /** Position for ALTER TABLE ADD COLUMN. */
    public function after(string $column): self
    {
        $this->after = Identifier::assertValid($column);

        return $this;
    }

    /**
     * @param callable(string): string $quote value quoting function
     */
    public function toSql(callable $quote): string
    {
        $sql = Identifier::quote($this->name) . ' ' . $this->type;
        if ($this->unsigned) {
            $sql .= ' UNSIGNED';
        }
        $sql .= $this->nullable ? ' NULL' : ' NOT NULL';
        if ($this->hasDefault) {
            $sql .= ' DEFAULT ' . match (true) {
                $this->default === null => 'NULL',
                $this->defaultIsExpression => (string) $this->default,
                is_bool($this->default) => $this->default ? '1' : '0',
                is_int($this->default), is_float($this->default) => (string) $this->default,
                default => $quote((string) $this->default),
            };
        }
        if ($this->autoIncrement) {
            $sql .= ' AUTO_INCREMENT';
        }
        if ($this->comment !== null) {
            $sql .= ' COMMENT ' . $quote($this->comment);
        }
        if ($this->after !== null) {
            $sql .= ' AFTER ' . Identifier::quote($this->after);
        }

        return $sql;
    }
}
