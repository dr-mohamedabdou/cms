<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * SEO meta and the redirects manager (DATABASE_SCHEMA.md §5.7, ADR-028).
 * seo_meta is keyed by subject, so terms can join later; rows of purged
 * items are removed by a listener. Redirect sources are stored decoded,
 * with their language prefix; source_hash (SHA-256, hex) keeps the unique
 * key short.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('seo_meta', static function (Blueprint $t): void {
            $t->string('subject_type', 32);
            $t->bigInteger('subject_id');
            $t->string('title', 191)->nullable();
            $t->string('description', 500)->nullable();
            $t->boolean('noindex')->default(false);
            $t->boolean('nofollow')->default(false);
            $t->uuid('image_uuid')->nullable()->comment('public image in the media library');
            $t->dateTime('updated_at');
            $t->primary(['subject_type', 'subject_id']);
        });

        $schema->create('redirects', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('source_path', 1024);
            $t->char('source_hash', 64);
            $t->string('target', 2048)->nullable()->comment('site path or http(s) URL; NULL for 410');
            $t->smallInteger('status_code');
            $t->integer('hits')->default(0);
            $t->dateTime('last_hit_at')->nullable();
            $t->foreignId('created_by')->nullable();
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['uuid']);
            $t->unique(['source_hash']);
            $t->foreign('created_by')->references('users')->onDelete('SET NULL');
            $t->foreign('updated_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('redirects');
        $schema->drop('seo_meta');
    }
};
