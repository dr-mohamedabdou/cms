<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

/**
 * "Was this page helpful?" answers (ADR-042): the page answered about and
 * the answer, with no visitor data. A page's title is the one it had at
 * its latest answer, so the report needs no lookup per page.
 */
return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('pages', function (Table $table): void {
            $table->id();
            $table->uuid('item');
            $table->string('type', 64);
            $table->string('language', 12);
            $table->string('title', 255);
            $table->dateTime('updated_at');
            $table->unique(['item']);
        });
        $schema->create('answers', function (Table $table): void {
            $table->id();
            $table->bigInteger('page_id')->unsigned();
            // FeedbackStore::OUTCOMES: yes, no, or no with a reason.
            $table->integer('outcome')->unsigned();
            $table->dateTime('created_at');
            // The report counts a period's answers by page, answer and reason from this index alone.
            $table->index(['created_at', 'page_id', 'outcome']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('answers');
        $schema->drop('pages');
    }
};
