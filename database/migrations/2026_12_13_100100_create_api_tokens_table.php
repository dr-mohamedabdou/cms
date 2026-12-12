<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Personal access tokens for the content REST API (DATABASE_SCHEMA.md §5,
 * ADR-029). Only the SHA-256 hash of a token is stored; the plain token is
 * shown once, when it is created.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('api_tokens', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('user_id');
            $t->string('name', 100);
            $t->char('token_prefix', 8)->comment('first characters after cms_pat_, for display');
            $t->char('token_hash', 64);
            $t->json('scopes');
            $t->json('allowed_ips')->nullable();
            $t->dateTime('last_used_at')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->dateTime('created_at');
            $t->unique(['uuid']);
            $t->unique(['token_hash']);
            $t->index(['user_id']);
            $t->foreign('user_id')->references('users')->onDelete('CASCADE');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('api_tokens');
    }
};
