<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Management API v1 (ADR-030; DATABASE_SCHEMA.md §5.9; API_DOCUMENTATION.md
 * §4): paired central platforms, the nonces of their signed requests and the
 * one-time pairing codes. Nonces and codes are transient and not backed up.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('management_peers', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('platform_id', 64);
            $t->string('name', 191);
            $t->string('base_url', 255)->nullable();
            $t->fixedBinary('public_key', 32);
            $t->string('key_id', 96);
            $t->json('scopes');
            $t->enum('mode', ['pull', 'push', 'both'])->default('pull');
            $t->enum('status', ['pending', 'active', 'revoked']);
            $t->foreignId('paired_by')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('paired_at')->nullable();
            $t->dateTime('last_seen_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->unique(['uuid']);
            $t->index(['key_id', 'status']);
            $t->index(['status']);
            $t->foreign('paired_by')->references('users')->onDelete('SET NULL');
        });

        $schema->create('management_nonces', static function (Blueprint $t): void {
            $t->fixedBinary('nonce', 16);
            $t->foreignId('peer_id');
            $t->dateTime('expires_at');
            $t->primary(['nonce']);
            $t->index(['expires_at']);
            $t->foreign('peer_id')->references('management_peers')->onDelete('CASCADE');
        });

        $schema->create('management_pairing_codes', static function (Blueprint $t): void {
            $t->id();
            $t->char('code_hash', 64);
            $t->json('scopes');
            $t->enum('mode', ['pull', 'push', 'both'])->default('pull');
            $t->foreignId('created_by')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->dateTime('used_at')->nullable();
            $t->unique(['code_hash']);
            $t->index(['expires_at']);
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('management_pairing_codes');
        $schema->drop('management_nonces');
        $schema->drop('management_peers');
    }
};
