<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Installation identity (DATABASE_SCHEMA.md §5.1). Single row, id = 1.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('system_identity', static function (Blueprint $t): void {
            $t->tinyInteger('id')->unsigned();
            $t->fixedBinary('installation_uuid', 16);
            $t->string('core_version', 32);
            $t->string('schema_version', 64);
            $t->binary('public_key', 32);
            $t->binary('private_key_enc', 255)->comment('Ed25519 secret key, encrypted with the app key');
            $t->char('fingerprint', 64)->comment('SHA-256 of uuid + canonical base URL + DB name');
            $t->string('environment', 16);
            $t->dateTime('installed_at');
            $t->dateTime('updated_at');
            $t->primary(['id']);
            $t->unique(['installation_uuid']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('system_identity');
    }
};
