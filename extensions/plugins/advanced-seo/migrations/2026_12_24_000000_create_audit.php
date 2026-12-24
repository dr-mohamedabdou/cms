<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

/*
 * The SEO audit (ADR-041): one row per checked live page, its findings
 * (with the page's details copied, so the report reads one table), the
 * links it holds (to recheck it when what they lead to changes), canonical
 * address mappings and the daily pass's position.
 */
return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('pages', function (Table $table): void {
            $table->id();
            $table->string('item', 36);
            $table->string('type', 64);
            $table->string('language', 16);
            $table->string('title', 191);
            $table->string('path', 1000);
            $table->string('title_hash', 64);
            $table->string('description_hash', 64)->nullable();
            $table->dateTime('checked_at');
            $table->unique(['item']);
            $table->index(['language', 'title_hash']);
            $table->index(['language', 'description_hash']);
            $table->index(['checked_at']);
        });
        $schema->create('findings', function (Table $table): void {
            $table->id();
            $table->string('item', 36);
            $table->string('type', 64);
            $table->string('language', 16);
            $table->string('title', 191);
            $table->string('path', 1000);
            $table->string('kind', 32);
            $table->string('severity', 16);
            $table->string('detail', 500)->default('');
            $table->index(['item']);
            // In the report's order (finding, title), so a page of it reads
            // only its own rows, with or without the filters.
            $table->index(['severity', 'kind', 'title', 'id']);
            $table->index(['severity', 'language', 'type', 'kind', 'title', 'id']);
            $table->index(['severity', 'language', 'kind', 'title', 'id']);
            $table->index(['severity', 'type', 'kind', 'title', 'id']);
        });
        $schema->create('links', function (Table $table): void {
            $table->id();
            $table->string('item', 36);
            $table->string('target_item', 36)->nullable();
            $table->string('path_hash', 64);
            $table->index(['item']);
            $table->index(['target_item']);
            $table->index(['path_hash']);
        });
        $schema->create('canonicals', function (Table $table): void {
            $table->id();
            $table->string('item', 36);
            $table->string('target_item', 36)->nullable();
            $table->string('target_url', 2000)->nullable();
            $table->dateTime('created_at');
            $table->unique(['item']);
        });
        $schema->create('state', function (Table $table): void {
            $table->id();
            $table->string('name', 64);
            $table->text('value');
            $table->unique(['name']);
        });
    }

    public function down(Schema $schema): void
    {
        foreach (['state', 'canonicals', 'links', 'findings', 'pages'] as $name) {
            $schema->drop($name);
        }
    }
};
