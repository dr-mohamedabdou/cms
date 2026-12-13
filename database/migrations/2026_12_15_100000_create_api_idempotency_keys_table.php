<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Idempotency-Key for content API writes (ADR-031; DATABASE_SCHEMA.md
 * §5.6a; API_DOCUMENTATION.md §1). One row per token and key, holding the
 * first response for 24 hours. Transient: not backed up.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('api_idempotency_keys', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('token_id');
            $t->char('key_hash', 64);
            $t->char('request_hash', 64);
            $t->smallInteger('response_status')->unsigned()->nullable();
            $t->json('response_headers')->nullable();
            $t->mediumText('response_body')->nullable();
            $t->dateTime('created_at');
            $t->dateTime('expires_at');
            $t->unique(['token_id', 'key_hash']);
            $t->index(['expires_at']);
            $t->foreign('token_id')->references('api_tokens')->onDelete('CASCADE');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('api_idempotency_keys');
    }
};
