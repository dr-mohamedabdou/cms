<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Installed extensions (DATABASE_SCHEMA.md §5.1, ADR-029): plugins, uploaded
 * themes and applied starter packs. The table is the record; the runtime
 * reads storage/extensions/plugins.json, which is rebuilt from it.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('extensions', static function (Blueprint $t): void {
            $t->id();
            $t->enum('type', ['plugin', 'theme', 'starter_pack']);
            $t->string('slug', 96);
            $t->string('version', 64);
            $t->enum('status', ['installed', 'active', 'inactive', 'failed', 'applied']);
            $t->json('manifest');
            $t->char('manifest_hash', 64);
            $t->char('package_checksum', 64)->nullable();
            $t->enum('signature_status', ['verified', 'unsigned', 'invalid'])->default('unsigned');
            $t->string('signature_key_id', 96)->nullable();
            $t->json('permissions_requested');
            $t->json('permissions_granted');
            $t->foreignId('installed_by')->nullable();
            $t->dateTime('installed_at');
            $t->dateTime('activated_at')->nullable();
            $t->dateTime('updated_at');
            $t->text('last_error')->nullable();
            $t->dateTime('failed_at')->nullable();
            $t->unique(['type', 'slug']);
            $t->foreign('installed_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('extensions');
    }
};
