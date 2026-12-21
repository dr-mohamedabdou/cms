<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('forms', function (Table $table): void {
            $table->id();
            $table->uuid();
            $table->uuid('translation_group');
            $table->string('language', 12);
            $table->string('title');
            $table->string('status', 16)->default('open');
            $table->json('fields');
            $table->json('settings');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['uuid']);
            $table->unique(['translation_group', 'language']);
        });
        $schema->create('submissions', function (Table $table): void {
            $table->id();
            $table->uuid();
            $table->bigInteger('form_id')->unsigned();
            $table->string('language', 12);
            $table->json('data');
            $table->dateTime('created_at');
            $table->unique(['uuid']);
            $table->index(['form_id', 'created_at']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('submissions');
        $schema->drop('forms');
    }
};
