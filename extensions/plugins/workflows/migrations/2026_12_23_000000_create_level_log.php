<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

/*
 * Review times (ADR-036): one row per level a round passes through, with when
 * it started and ended, how it ended (approved, rejected, restarted by an
 * edit, or closed) and the reminders sent while it waited.
 */
return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('levels', function (Table $table): void {
            $table->id();
            $table->bigInteger('round_id')->unsigned();
            $table->integer('level');
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('outcome', 16)->default('open');
            $table->integer('reminders')->default(0);
            $table->boolean('escalated')->default(false);
            $table->index(['round_id', 'outcome']);
            $table->index(['started_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('levels');
    }
};
