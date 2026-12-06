<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * In-app notifications, one row per recipient (ADR-024; DATABASE_SCHEMA.md §5.1).
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('notifications', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('user_id');
            $t->string('type', 96);
            $t->enum('level', ['info', 'success', 'warning', 'danger']);
            $t->json('data');
            $t->string('link', 512)->nullable();
            $t->dateTime('read_at')->nullable();
            $t->dateTime('created_at');
            $t->unique(['uuid']);
            $t->index(['user_id', 'read_at']);
            $t->index(['created_at']);
            $t->foreign('user_id')->references('users')->onDelete('CASCADE');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('notifications');
    }
};
