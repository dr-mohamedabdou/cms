<?php

declare(strict_types=1);

use Cms\Extension\Api\Database\PluginMigration;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;

return new class extends PluginMigration {
    public function up(Schema $schema): void
    {
        $schema->create('plans', function (Table $table): void {
            $table->id();
            $table->uuid();
            $table->string('type_key', 64);
            $table->uuid('section_group')->nullable();
            $table->string('section_title', 512)->nullable();
            $table->string('language', 12)->nullable();
            $table->json('levels');
            $table->json('escalation');
            $table->boolean('allow_owner')->default(false);
            $table->boolean('allow_repeat')->default(false);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['uuid']);
            $table->index(['type_key']);
        });
        $schema->create('rounds', function (Table $table): void {
            $table->id();
            $table->uuid();
            $table->uuid('item_uuid');
            $table->string('item_title', 512);
            $table->string('type_key', 64);
            $table->string('language', 12);
            $table->uuid('plan_uuid');
            $table->json('levels');
            $table->boolean('allow_owner')->default(false);
            $table->boolean('allow_repeat')->default(false);
            $table->json('escalation');
            $table->uuid('owner_uuid')->nullable();
            $table->uuid('revision_uuid')->nullable();
            $table->integer('revision_number')->default(0);
            $table->string('status', 16)->default('open');
            $table->integer('level')->default(0);
            $table->dateTime('level_started_at');
            $table->integer('reminders')->default(0);
            $table->boolean('escalated')->default(false);
            $table->boolean('notify')->default(false);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['uuid']);
            $table->index(['item_uuid', 'status']);
            $table->index(['status', 'level_started_at']);
        });
        $schema->create('approvals', function (Table $table): void {
            $table->id();
            $table->bigInteger('round_id')->unsigned();
            $table->integer('level');
            $table->uuid('user_uuid');
            $table->uuid('revision_uuid')->nullable();
            $table->dateTime('created_at');
            $table->index(['round_id', 'level']);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->drop('approvals');
        $schema->drop('rounds');
        $schema->drop('plans');
    }
};
