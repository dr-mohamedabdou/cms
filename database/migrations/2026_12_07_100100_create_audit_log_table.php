<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Tamper-evident audit log (DATABASE_SCHEMA.md §5.8, SECURITY.md §7). Insert-only.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('audit_log', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->dateTime('occurred_at');
            $t->enum('actor_type', ['user', 'api_token', 'management', 'system', 'plugin', 'cli', 'anonymous']);
            $t->string('actor_id', 64)->nullable();
            $t->string('actor_label', 191);
            $t->string('action', 96);
            $t->string('subject_type', 64)->nullable();
            $t->string('subject_id', 64)->nullable();
            $t->binary('ip', 16)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->char('request_id', 26)->nullable();
            $t->json('context');
            $t->fixedBinary('prev_hash', 32);
            $t->fixedBinary('hash', 32);
            $t->unique(['uuid']);
            $t->index(['occurred_at']);
            $t->index(['actor_type', 'actor_id']);
            $t->index(['subject_type', 'subject_id']);
            $t->index(['action']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('audit_log');
    }
};
