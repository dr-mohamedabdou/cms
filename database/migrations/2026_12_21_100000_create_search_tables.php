<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * The built-in search index (ADR-034; DATABASE_SCHEMA.md §5.9). One
 * document per content item, its normalised terms with weights, and the
 * state of the index (empty until the first rebuild has finished). Terms
 * are VARBINARY so they compare byte for byte, whatever the collation.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('search_documents', static function (Blueprint $t): void {
            $t->foreignId('content_item_id');
            $t->string('language_code', 16);
            $t->string('type_key', 64);
            $t->text('title');
            $t->text('excerpt');
            $t->mediumText('body');
            $t->dateTime('item_date');
            $t->dateTime('indexed_at');
            $t->primary(['content_item_id']);
            // Covers the join that filters and orders ranked terms.
            $t->index(['content_item_id', 'language_code', 'type_key', 'item_date']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
        });

        $schema->create('search_terms', static function (Blueprint $t): void {
            $t->binary('term', 256);
            $t->foreignId('content_item_id');
            $t->smallInteger('weight')->unsigned();
            $t->primary(['term', 'content_item_id']);
            $t->index(['content_item_id']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
        });

        $schema->create('search_state', static function (Blueprint $t): void {
            $t->tinyInteger('id')->unsigned();
            $t->string('status', 16);
            $t->bigInteger('cursor')->unsigned();
            $t->integer('documents')->unsigned();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->primary(['id']);
        });
        // A new site has no content yet: its index is complete from the start
        // and grows with each save. A site upgraded from an earlier version
        // is indexed by the scheduler (search.ensure), and until that has
        // finished, search keeps using the title-and-excerpt match.
        $empty = !$db->table('content_items')->exists();
        $db->statement(
            'INSERT INTO ' . $db->quoteTable('search_state') . ' (`id`, `status`, `cursor`, `documents`, `finished_at`) VALUES (1, ?, 0, 0, ' . ($empty ? 'UTC_TIMESTAMP(6)' : 'NULL') . ')',
            [$empty ? 'ready' : 'empty'],
        );
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (['search_state', 'search_terms', 'search_documents'] as $table) {
            $schema->drop($table);
        }
    }
};
