<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Routing, menus and regions (DATABASE_SCHEMA.md §5.6 and §5.7, ADR-027).
 * Paths are stored without the language prefix, so changing a prefix needs
 * no rewrite; path_hash (SHA-256 of the path, hex) keeps the unique key
 * short. Permissions come from rbac:sync.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('url_paths', static function (Blueprint $t): void {
            $t->id();
            $t->string('language_code', 16);
            $t->string('path', 1024);
            $t->char('path_hash', 64);
            $t->string('subject_type', 32);
            $t->bigInteger('subject_id');
            $t->boolean('is_canonical');
            $t->dateTime('created_at');
            $t->unique(['language_code', 'path_hash']);
            $t->index(['subject_type', 'subject_id', 'is_canonical']);
            $t->foreign('language_code')->references('languages', 'code')->onDelete('CASCADE');
        });

        $schema->create('menus', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('key', 64);
            $t->string('language_code', 16);
            $t->uuid('translation_group_uuid');
            $t->string('name', 191);
            $t->timestamps();
            $t->unique(['uuid']);
            $t->unique(['key', 'language_code']);
            $t->index(['translation_group_uuid']);
            $t->foreign('language_code')->references('languages', 'code')->onDelete('CASCADE');
        });

        $schema->create('menu_items', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('menu_id');
            $t->foreignId('parent_id')->nullable();
            $t->enum('type', ['content', 'term', 'archive', 'url', 'label']);
            $t->string('target', 191)->nullable()->comment('content or term UUID, or content type key for archives');
            $t->string('url', 2048)->nullable();
            $t->string('label', 255)->nullable()->comment('NULL: the target title');
            $t->json('attributes');
            $t->string('audience', 16)->comment('all, guests or signed_in');
            $t->integer('sort');
            $t->unique(['uuid']);
            $t->index(['menu_id', 'parent_id', 'sort']);
            $t->foreign('menu_id')->references('menus')->onDelete('CASCADE');
            $t->foreign('parent_id')->references('menu_items')->onDelete('CASCADE');
        });

        $schema->create('menu_location_assignments', static function (Blueprint $t): void {
            $t->string('theme_slug', 64);
            $t->string('location', 64);
            $t->string('language_code', 16);
            $t->foreignId('menu_id');
            $t->primary(['theme_slug', 'location', 'language_code']);
            $t->foreign('menu_id')->references('menus')->onDelete('CASCADE');
            $t->foreign('language_code')->references('languages', 'code')->onDelete('CASCADE');
        });

        $schema->create('region_blocks', static function (Blueprint $t): void {
            $t->id();
            $t->string('theme_slug', 64);
            $t->string('region', 64);
            $t->string('language_code', 16);
            $t->json('block');
            $t->string('audience', 16)->comment('all, guests or signed_in');
            $t->integer('sort');
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->index(['theme_slug', 'region', 'language_code', 'sort']);
            $t->foreign('language_code')->references('languages', 'code')->onDelete('CASCADE');
            $t->foreign('updated_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (['region_blocks', 'menu_location_assignments', 'menu_items', 'menus', 'url_paths'] as $table) {
            $schema->drop($table);
        }
    }
};
