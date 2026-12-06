<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Namespaced settings (DATABASE_SCHEMA.md §5.1). The foreign key from
 * updated_by to users is added with the users table in Phase 4.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('settings', static function (Blueprint $t): void {
            $t->id();
            $t->string('namespace', 64);
            $t->string('key', 128);
            $t->json('value');
            $t->boolean('autoload')->default(true);
            $t->bigInteger('updated_by')->unsigned()->nullable();
            $t->dateTime('updated_at');
            $t->unique(['namespace', 'key']);
            $t->index(['autoload']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('settings');
    }
};
