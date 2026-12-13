<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Core updates and their outcome (ADR-030; DATABASE_SCHEMA.md §5.9). Like
 * `backups`, this table is not part of a backup, so a rollback keeps the
 * record of what happened.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('update_history', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('component', 96);
            $t->string('from_version', 32);
            $t->string('to_version', 32);
            $t->char('package_checksum', 64);
            $t->string('signature_key_id', 96);
            $t->enum('status', ['staged', 'succeeded', 'rolled_back', 'failed']);
            $t->uuid('backup_uuid')->nullable();
            $t->mediumText('log')->nullable();
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->unique(['uuid']);
            $t->index(['status', 'started_at']);
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('update_history');
    }
};
