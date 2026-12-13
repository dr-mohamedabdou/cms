<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * The scheduler's task state and the job queue (ADR-030).
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('scheduled_tasks', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 120);
            $t->dateTime('next_run_at')->nullable();
            $t->dateTime('last_started_at')->nullable();
            $t->dateTime('last_finished_at')->nullable();
            $t->enum('last_status', ['running', 'succeeded', 'failed'])->nullable();
            $t->string('last_summary', 255)->nullable();
            $t->text('last_error')->nullable();
            $t->integer('run_count')->unsigned()->default(0);
            $t->integer('failure_count')->unsigned()->default(0);
            $t->unique(['name']);
        });

        $schema->create('jobs', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('type', 120);
            $t->json('payload');
            $t->enum('status', ['queued', 'running', 'succeeded', 'failed']);
            $t->tinyInteger('attempts')->unsigned()->default(0);
            $t->tinyInteger('max_attempts')->unsigned()->default(3);
            $t->dateTime('available_at');
            $t->dateTime('reserved_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->string('result', 255)->nullable();
            $t->text('last_error')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->dateTime('created_at');
            $t->unique(['uuid']);
            $t->index(['status', 'available_at']);
            $t->index(['type', 'status']);
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('jobs');
        $schema->drop('scheduled_tasks');
    }
};
