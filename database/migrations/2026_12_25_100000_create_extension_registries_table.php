<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Extension registries (ADR-044; DATABASE_SCHEMA.md §5.9): the last index
 * each configured registry gave that verified, with its signature, so that
 * it can be checked again and an older index (a lower serial) is refused.
 * The registry itself is configured in config/security.php.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('extension_registries', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 64);
            $t->bigInteger('serial')->unsigned()->nullable();
            $t->dateTime('built_at')->nullable();
            $t->dateTime('accepted_at')->nullable();
            $t->string('source', 16)->nullable();
            $t->char('index_sha256', 64)->nullable();
            $t->longText('index_json')->nullable();
            $t->text('signature')->nullable();
            $t->dateTime('last_attempt_at')->nullable();
            $t->string('last_error', 500)->nullable();
            $t->unique(['name']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('extension_registries');
    }
};
