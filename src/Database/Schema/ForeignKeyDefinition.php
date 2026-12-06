<?php

declare(strict_types=1);

namespace Cms\Database\Schema;

use Cms\Database\Identifier;

final class ForeignKeyDefinition
{
    private const array ACTIONS = ['CASCADE', 'SET NULL', 'RESTRICT', 'NO ACTION'];

    public ?string $referencedTable = null;

    public string $referencedColumn = 'id';

    public string $onDelete = 'RESTRICT';

    public string $onUpdate = 'CASCADE';

    /**
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns, public readonly string $name)
    {
        foreach ($columns as $column) {
            Identifier::assertValid($column);
        }
    }

    /** Unprefixed table name; the prefix is applied when SQL is compiled. */
    public function references(string $table, string $column = 'id'): self
    {
        $this->referencedTable = Identifier::assertValid($table);
        $this->referencedColumn = Identifier::assertValid($column);

        return $this;
    }

    public function onDelete(string $action): self
    {
        $this->onDelete = self::action($action);

        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = self::action($action);

        return $this;
    }

    private static function action(string $action): string
    {
        $action = strtoupper($action);
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException(sprintf('Unsupported referential action "%s".', $action));
        }

        return $action;
    }
}
