<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Local backups (ADR-030; DATABASE_SCHEMA.md §5.9). The file itself lives in
 * storage/backups/{location}; only its name is stored. This table is not
 * part of a backup and is kept as it is by a restore.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('backups', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('provider', 32)->default('local');
            $t->enum('type', ['database', 'full']);
            $t->enum('trigger', ['manual', 'scheduled', 'pre_restore', 'pre_update', 'imported']);
            $t->enum('status', ['running', 'succeeded', 'failed']);
            $t->string('location', 255);
            $t->bigInteger('size')->unsigned()->default(0);
            $t->char('checksum_sha256', 64)->nullable();
            $t->boolean('encrypted')->default(false);
            $t->boolean('includes_config')->default(false);
            $t->string('core_version', 32);
            $t->string('note', 255)->nullable();
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->text('error')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->unique(['uuid']);
            $t->index(['status', 'started_at']);
            $t->index(['trigger', 'started_at']);
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('backups');
    }
};
