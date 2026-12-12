<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('notes', function (Table $table): void {
            $table->id();
            $table->string('title');
            $table->uuid('content_uuid')->nullable();
            $table->dateTime('created_at');
            $table->index(['content_uuid']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('notes');
    }
};
