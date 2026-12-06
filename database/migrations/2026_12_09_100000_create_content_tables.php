<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * The content engine (DATABASE_SCHEMA.md §5.4, ADR-025). Seeds the editorial
 * and direct workflows, the core content types (page, post, reusable block)
 * and the category and tag taxonomies. Permissions come from rbac:sync.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('workflows', static function (Blueprint $t): void {
            $t->id();
            $t->string('key', 64);
            $t->json('name');
            $t->json('definition');
            $t->boolean('is_default')->default(false);
            $t->string('source', 96)->default('core');
            $t->timestamps();
            $t->unique(['key']);
        });

        $schema->create('content_types', static function (Blueprint $t): void {
            $t->id();
            $t->string('key', 64);
            $t->json('name');
            $t->json('name_plural');
            $t->string('source', 96)->default('core');
            $t->boolean('is_hierarchical')->default(false);
            $t->boolean('is_routable')->default(true);
            $t->boolean('has_archive')->default(false);
            $t->json('url_base')->nullable();
            $t->json('supports');
            $t->foreignId('workflow_id');
            $t->string('default_template', 128)->nullable();
            $t->json('settings');
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->unique(['key']);
            $t->foreign('workflow_id')->references('workflows')->onDelete('RESTRICT');
        });

        $schema->create('field_groups', static function (Blueprint $t): void {
            $t->id();
            $t->string('key', 64);
            $t->json('name');
            $t->string('source', 96)->default('core');
            $t->json('location_rules');
            $t->enum('position', ['main', 'sidebar'])->default('main');
            $t->smallInteger('sort')->default(0);
            $t->timestamps();
            $t->unique(['key']);
        });

        $schema->create('field_definitions', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('field_group_id');
            $t->string('key', 64);
            $t->string('type', 64);
            $t->json('label');
            $t->json('help');
            $t->json('config');
            $t->boolean('is_required')->default(false);
            $t->boolean('is_translatable')->default(true);
            $t->boolean('is_indexed')->default(false);
            $t->smallInteger('sort')->default(0);
            $t->timestamps();
            $t->unique(['field_group_id', 'key']);
            $t->foreign('field_group_id')->references('field_groups')->onDelete('CASCADE');
        });

        $schema->create('content_items', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('content_type_id');
            $t->string('language_code', 16);
            $t->uuid('translation_group_uuid');
            $t->foreignId('parent_id')->nullable();
            $t->foreignId('parent_scope')->default(0)->comment('parent_id, or 0 at the top level: makes the slug key unique');
            $t->string('slug', 191);
            $t->string('title', 512);
            $t->enum('status', ['draft', 'in_review', 'scheduled', 'published', 'archived', 'trash']);
            $t->string('trashed_status', 16)->nullable()->comment('status before the item was trashed');
            $t->foreignId('author_id')->nullable();
            $t->foreignId('owner_id')->nullable();
            $t->foreignId('current_revision_id')->nullable()->comment('working copy');
            $t->foreignId('published_revision_id')->nullable()->comment('live copy');
            $t->integer('revision_count')->default(0);
            $t->string('template', 128)->nullable();
            $t->enum('visibility', ['public', 'private', 'roles', 'password'])->default('public');
            $t->string('password_hash', 255)->nullable();
            $t->integer('menu_order')->default(0);
            $t->dateTime('publish_at')->nullable();
            $t->dateTime('unpublish_at')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->string('source_tag', 96)->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['uuid']);
            $t->unique(['content_type_id', 'language_code', 'parent_scope', 'slug']);
            $t->unique(['translation_group_uuid', 'language_code']);
            $t->index(['status', 'publish_at']);
            $t->index(['status', 'unpublish_at']);
            $t->index(['content_type_id', 'language_code', 'status', 'published_at']);
            $t->index(['content_type_id', 'updated_at']);
            $t->index(['content_type_id', 'status', 'updated_at']);
            $t->index(['owner_id']);
            $t->index(['parent_id']);
            $t->foreign('content_type_id')->references('content_types')->onDelete('RESTRICT');
            $t->foreign('language_code')->references('languages', 'code')->onDelete('RESTRICT');
            $t->foreign('parent_id')->references('content_items')->onDelete('RESTRICT');
            $t->foreign('author_id')->references('users')->onDelete('SET NULL');
            $t->foreign('owner_id')->references('users')->onDelete('SET NULL');
        });

        $schema->create('content_revisions', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('content_item_id');
            $t->integer('number');
            $t->string('title', 512);
            $t->text('excerpt')->nullable();
            $t->json('fields');
            $t->json('blocks');
            $t->smallInteger('schema_version')->default(1);
            $t->foreignId('author_id')->nullable();
            $t->string('note', 255)->nullable();
            $t->dateTime('created_at');
            $t->unique(['uuid']);
            $t->unique(['content_item_id', 'number']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
            $t->foreign('author_id')->references('users')->onDelete('SET NULL');
        });

        $schema->create('content_field_index', static function (Blueprint $t): void {
            $t->foreignId('content_item_id');
            $t->string('field_key', 64);
            $t->smallInteger('position')->unsigned();
            $t->string('value_string', 191)->nullable();
            $t->decimal('value_number', 20, 6)->nullable();
            $t->dateTime('value_datetime')->nullable();
            $t->uuid('value_ref_uuid')->nullable();
            $t->primary(['content_item_id', 'field_key', 'position']);
            $t->index(['field_key', 'value_string']);
            $t->index(['field_key', 'value_number']);
            $t->index(['field_key', 'value_datetime']);
            $t->index(['field_key', 'value_ref_uuid']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
        });

        $schema->create('content_relations', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('from_item_id');
            $t->uuid('to_item_uuid');
            $t->string('relation_key', 64);
            $t->smallInteger('sort')->default(0);
            $t->index(['from_item_id', 'relation_key']);
            $t->index(['to_item_uuid', 'relation_key']);
            $t->foreign('from_item_id')->references('content_items')->onDelete('CASCADE');
        });

        $schema->create('content_visibility_roles', static function (Blueprint $t): void {
            $t->foreignId('content_item_id');
            $t->foreignId('role_id');
            $t->primary(['content_item_id', 'role_id']);
            $t->index(['role_id']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
            $t->foreign('role_id')->references('roles')->onDelete('CASCADE');
        });

        $schema->create('taxonomies', static function (Blueprint $t): void {
            $t->id();
            $t->string('key', 64);
            $t->json('name');
            $t->boolean('is_hierarchical')->default(false);
            $t->json('content_types');
            $t->json('url_base')->nullable();
            $t->string('source', 96)->default('core');
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->unique(['key']);
        });

        $schema->create('terms', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->foreignId('taxonomy_id');
            $t->string('language_code', 16);
            $t->uuid('translation_group_uuid');
            $t->foreignId('parent_id')->nullable();
            $t->string('name', 191);
            $t->string('slug', 191);
            $t->text('description')->nullable();
            $t->integer('sort')->default(0);
            $t->timestamps();
            $t->unique(['uuid']);
            $t->unique(['taxonomy_id', 'language_code', 'slug']);
            $t->unique(['translation_group_uuid', 'language_code']);
            $t->index(['parent_id']);
            $t->foreign('taxonomy_id')->references('taxonomies')->onDelete('CASCADE');
            $t->foreign('language_code')->references('languages', 'code')->onDelete('RESTRICT');
            $t->foreign('parent_id')->references('terms')->onDelete('RESTRICT');
        });

        $schema->create('content_terms', static function (Blueprint $t): void {
            $t->foreignId('content_item_id');
            $t->foreignId('term_id');
            $t->smallInteger('sort')->default(0);
            $t->primary(['content_item_id', 'term_id']);
            $t->index(['term_id']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
            $t->foreign('term_id')->references('terms')->onDelete('CASCADE');
        });

        $schema->create('workflow_events', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('content_item_id');
            $t->foreignId('revision_id')->nullable();
            $t->string('transition', 64);
            $t->string('from_state', 32);
            $t->string('to_state', 32);
            $t->foreignId('actor_id')->nullable();
            $t->text('comment')->nullable();
            $t->dateTime('created_at');
            $t->index(['content_item_id', 'created_at']);
            $t->foreign('content_item_id')->references('content_items')->onDelete('CASCADE');
            $t->foreign('revision_id')->references('content_revisions')->onDelete('SET NULL');
            $t->foreign('actor_id')->references('users')->onDelete('SET NULL');
        });

        $this->seed($db);
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (['workflow_events', 'content_terms', 'terms', 'taxonomies', 'content_visibility_roles', 'content_relations', 'content_field_index', 'content_revisions', 'content_items', 'field_definitions', 'field_groups', 'content_types', 'workflows'] as $table) {
            $schema->drop($table);
        }
    }

    private function seed(Connection $db): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $json = static fn(mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $editorial = [
            'states' => ['draft', 'in_review', 'published', 'archived'],
            'initial' => 'draft',
            'transitions' => [
                'submit' => ['from' => ['draft'], 'to' => 'in_review', 'requires' => 'edit'],
                'approve' => ['from' => ['in_review'], 'to' => 'published', 'requires' => 'publish'],
                'reject' => ['from' => ['in_review'], 'to' => 'draft', 'requires' => 'publish', 'comment' => true],
                'publish' => ['from' => ['draft', 'archived', 'published', 'scheduled'], 'to' => 'published', 'requires' => 'publish'],
                'unpublish' => ['from' => ['published', 'scheduled'], 'to' => 'draft', 'requires' => 'publish'],
                'archive' => ['from' => ['draft', 'published'], 'to' => 'archived', 'requires' => 'publish'],
            ],
        ];
        $direct = [
            'states' => ['draft', 'published', 'archived'],
            'initial' => 'draft',
            'transitions' => [
                'publish' => ['from' => ['draft', 'archived', 'published', 'scheduled'], 'to' => 'published', 'requires' => 'publish'],
                'unpublish' => ['from' => ['published', 'scheduled'], 'to' => 'draft', 'requires' => 'publish'],
                'archive' => ['from' => ['draft', 'published'], 'to' => 'archived', 'requires' => 'publish'],
            ],
        ];
        $workflowIds = [];
        foreach ([
            'editorial' => [['en' => 'Editorial review', 'ar' => 'مراجعة تحريرية'], $editorial, true],
            'direct' => [['en' => 'Direct publishing', 'ar' => 'نشر مباشر'], $direct, false],
        ] as $key => [$name, $definition, $default]) {
            $workflowIds[$key] = $db->table('workflows')->insertGetId([
                'key' => $key,
                'name' => $json($name),
                'definition' => $json($definition),
                'is_default' => $default,
                'source' => 'core',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $types = [
            'page' => [
                'name' => ['en' => 'Page', 'ar' => 'صفحة'],
                'name_plural' => ['en' => 'Pages', 'ar' => 'الصفحات'],
                'is_hierarchical' => true,
                'is_routable' => true,
                'has_archive' => false,
                'url_base' => null,
                'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'parent', 'menu_order', 'template'],
                'workflow' => 'editorial',
            ],
            'post' => [
                'name' => ['en' => 'Post', 'ar' => 'مقالة'],
                'name_plural' => ['en' => 'Posts', 'ar' => 'المقالات'],
                'is_hierarchical' => false,
                'is_routable' => true,
                'has_archive' => true,
                'url_base' => ['en' => 'news', 'ar' => 'akhbar'],
                'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
                'workflow' => 'editorial',
            ],
            'reusable_block' => [
                'name' => ['en' => 'Reusable block', 'ar' => 'كتلة قابلة لإعادة الاستخدام'],
                'name_plural' => ['en' => 'Reusable blocks', 'ar' => 'الكتل القابلة لإعادة الاستخدام'],
                'is_hierarchical' => false,
                'is_routable' => false,
                'has_archive' => false,
                'url_base' => null,
                'supports' => ['title', 'blocks', 'revisions'],
                'workflow' => 'direct',
            ],
        ];
        foreach ($types as $key => $type) {
            $db->table('content_types')->insert([
                'key' => $key,
                'name' => $json($type['name']),
                'name_plural' => $json($type['name_plural']),
                'source' => 'core',
                'is_hierarchical' => $type['is_hierarchical'],
                'is_routable' => $type['is_routable'],
                'has_archive' => $type['has_archive'],
                'url_base' => $type['url_base'] === null ? null : $json($type['url_base']),
                'supports' => $json($type['supports']),
                'workflow_id' => $workflowIds[$type['workflow']],
                'default_template' => null,
                'settings' => '{}',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ([
            'category' => [['en' => 'Categories', 'ar' => 'التصنيفات'], true, ['en' => 'category', 'ar' => 'tasnif']],
            'tag' => [['en' => 'Tags', 'ar' => 'الوسوم'], false, ['en' => 'tag', 'ar' => 'wasm']],
        ] as $key => [$name, $hierarchical, $urlBase]) {
            $db->table('taxonomies')->insert([
                'key' => $key,
                'name' => $json($name),
                'is_hierarchical' => $hierarchical,
                'content_types' => $json(['post']),
                'url_base' => $json($urlBase),
                'source' => 'core',
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
