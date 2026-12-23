<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * Columns and indexes of a plugin table. Tables are InnoDB, utf8mb4.
 * Foreign keys are not offered: a plugin table may not constrain core rows.
 *
 * @api
 */
interface Table
{
    /** An auto-increment BIGINT primary key. Never expose it; use uuid() for public identifiers. */
    public function id(string $name = 'id'): Column;

    /** BINARY(16) holding a UUID. */
    public function uuid(string $name = 'uuid'): Column;

    /** A VARCHAR column. */
    public function string(string $name, int $length = 191): Column;

    /** A TEXT column. */
    public function text(string $name): Column;

    /** An INT column. */
    public function integer(string $name): Column;

    /** A BIGINT column. */
    public function bigInteger(string $name): Column;

    /** A boolean column. */
    public function boolean(string $name): Column;

    /** A DECIMAL column. */
    public function decimal(string $name, int $precision = 20, int $scale = 6): Column;

    /** DATETIME(6) in UTC. */
    public function dateTime(string $name): Column;

    /** A DATE column. */
    public function date(string $name): Column;

    /** A JSON column. */
    public function json(string $name): Column;

    /** created_at and updated_at, DATETIME(6). */
    public function timestamps(): void;

    /**
     * Adds an index over the columns.
     *
     * @param list<string> $columns
     */
    public function index(array $columns): void;

    /**
     * Adds a unique index over the columns.
     *
     * @param list<string> $columns
     */
    public function unique(array $columns): void;

    /** Drops a column (in alter()). */
    public function dropColumn(string $name): void;
}
