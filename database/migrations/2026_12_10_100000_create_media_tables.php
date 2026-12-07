<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * The media library (DATABASE_SCHEMA.md §5.5, ADR-026). Deleting is
 * permanent, so media has no deleted_at; folders get a UUID for URLs.
 * Permissions come from rbac:sync.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('media_folders', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('parent_id')->nullable();
            $t->string('name', 191);
            $t->foreignId('created_by')->nullable();
            $t->timestamps();
            $t->unique(['uuid']);
            $t->index(['parent_id', 'name']);
            $t->foreign('parent_id')->references('media_folders')->onDelete('RESTRICT');
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
        });

        $schema->create('media', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->enum('disk', ['public', 'private']);
            $t->string('path', 512)->comment('relative to the disk root');
            $t->string('original_name', 255);
            $t->string('extension', 16);
            $t->enum('kind', ['image', 'document', 'audio', 'video']);
            $t->string('mime', 127);
            $t->bigInteger('size');
            $t->integer('width')->nullable();
            $t->integer('height')->nullable();
            $t->integer('duration')->nullable();
            $t->char('checksum_sha256', 64);
            $t->foreignId('folder_id')->nullable();
            $t->foreignId('uploaded_by')->nullable();
            $t->json('meta');
            $t->timestamps();
            $t->unique(['uuid']);
            $t->index(['checksum_sha256']);
            $t->index(['kind', 'created_at']);
            $t->index(['folder_id', 'created_at']);
            $t->index(['created_at']);
            $t->foreign('folder_id')->references('media_folders')->onDelete('RESTRICT');
            $t->foreign('uploaded_by')->references('users')->onDelete('SET NULL');
        });

        $schema->create('media_translations', static function (Blueprint $t): void {
            $t->foreignId('media_id');
            $t->string('language_code', 16);
            $t->string('title', 255)->nullable();
            $t->string('alt_text', 500)->nullable();
            $t->text('caption')->nullable();
            $t->primary(['media_id', 'language_code']);
            $t->foreign('media_id')->references('media')->onDelete('CASCADE');
            $t->foreign('language_code')->references('languages', 'code')->onDelete('CASCADE');
        });

        $schema->create('media_variants', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('media_id');
            $t->string('variant', 32);
            $t->string('path', 512);
            $t->string('mime', 127);
            $t->integer('width');
            $t->integer('height');
            $t->bigInteger('size');
            $t->unique(['media_id', 'variant']);
            $t->foreign('media_id')->references('media')->onDelete('CASCADE');
        });

        $schema->create('media_usage', static function (Blueprint $t): void {
            $t->foreignId('media_id');
            $t->string('subject_type', 64);
            $t->bigInteger('subject_id');
            $t->string('context', 64);
            $t->primary(['media_id', 'subject_type', 'subject_id', 'context']);
            $t->index(['subject_type', 'subject_id']);
            $t->foreign('media_id')->references('media')->onDelete('CASCADE');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (['media_usage', 'media_variants', 'media_translations', 'media', 'media_folders'] as $table) {
            $schema->drop($table);
        }
    }
};
