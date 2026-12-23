<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Phase 17 (ADR-036): the content activity report counts rows by creation
 * time over a period, so those columns get an index. For revisions and
 * workflow events it also holds the item, so the count by type reads the
 * index alone before it looks up each item.
 */
return new class extends Migration {
    private const array TABLES = [
        'content_items' => ['created_at'],
        'content_revisions' => ['created_at', 'content_item_id'],
        'workflow_events' => ['created_at', 'content_item_id'],
    ];

    public function up(Schema $schema, Connection $db): void
    {
        foreach (self::TABLES as $table => $columns) {
            $schema->table($table, static function (Blueprint $t) use ($columns): void {
                $t->index($columns);
            });
        }
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (self::TABLES as $table => $columns) {
            $schema->table($table, static function (Blueprint $t) use ($columns): void {
                $t->dropIndex($t->indexName('idx', $columns));
            });
        }
    }
};
