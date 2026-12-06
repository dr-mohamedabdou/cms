<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Users and access (DATABASE_SCHEMA.md §5.2, ADR-023).
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('users', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('email', 191)->comment('lower-cased');
            $t->string('username', 64)->nullable();
            $t->string('display_name', 191);
            $t->string('password_hash', 255)->nullable()->comment('NULL until an invited user sets a password');
            $t->enum('status', ['active', 'invited', 'suspended']);
            $t->string('admin_locale', 16)->default('en');
            $t->string('timezone', 64)->nullable();
            $t->binary('two_factor_secret_enc', 255)->nullable();
            $t->binary('two_factor_recovery_enc', 1024)->nullable();
            $t->dateTime('two_factor_enabled_at')->nullable();
            $t->bigInteger('two_factor_last_step')->unsigned()->nullable()->comment('TOTP replay protection');
            $t->smallInteger('failed_logins')->unsigned()->default(0);
            $t->dateTime('locked_until')->nullable();
            $t->dateTime('last_login_at')->nullable();
            $t->dateTime('password_changed_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['uuid']);
            $t->unique(['email']);
            $t->unique(['username']);
        });

        $schema->create('roles', static function (Blueprint $t): void {
            $t->id();
            $t->string('slug', 64);
            $t->json('name');
            $t->json('description')->nullable();
            $t->boolean('is_system')->default(false);
            $t->boolean('requires_2fa')->default(false);
            $t->timestamps();
            $t->unique(['slug']);
        });

        $schema->create('permissions', static function (Blueprint $t): void {
            $t->id();
            $t->string('key', 191);
            $t->json('description')->nullable();
            $t->string('source', 96)->default('core');
            $t->boolean('is_dangerous')->default(false);
            $t->unique(['key']);
        });

        $schema->create('role_permissions', static function (Blueprint $t): void {
            $t->foreignId('role_id');
            $t->foreignId('permission_id');
            $t->primary(['role_id', 'permission_id']);
            $t->foreign('role_id')->references('roles')->onDelete('CASCADE');
            $t->foreign('permission_id')->references('permissions')->onDelete('CASCADE');
        });

        $schema->create('user_roles', static function (Blueprint $t): void {
            $t->foreignId('user_id');
            $t->foreignId('role_id');
            $t->primary(['user_id', 'role_id']);
            $t->foreign('user_id')->references('users')->onDelete('CASCADE');
            $t->foreign('role_id')->references('roles')->onDelete('CASCADE');
        });

        $schema->create('user_tokens', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id');
            $t->enum('type', ['password_reset', 'invite', 'email_verify']);
            $t->char('token_hash', 64);
            $t->dateTime('expires_at');
            $t->dateTime('used_at')->nullable();
            $t->dateTime('created_at');
            $t->unique(['token_hash']);
            $t->index(['user_id', 'type']);
            $t->foreign('user_id')->references('users')->onDelete('CASCADE');
        });

        $schema->create('user_identities', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id');
            $t->string('provider', 64);
            $t->string('subject', 191);
            $t->json('data')->nullable();
            $t->dateTime('linked_at');
            $t->unique(['provider', 'subject']);
            $t->foreign('user_id')->references('users')->onDelete('CASCADE');
        });

        $schema->create('rate_limits', static function (Blueprint $t): void {
            $t->string('key', 191);
            $t->integer('hits')->unsigned();
            $t->dateTime('reset_at');
            $t->primary(['key']);
            $t->index(['reset_at']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        foreach (['rate_limits', 'user_identities', 'user_tokens', 'user_roles', 'role_permissions', 'permissions', 'roles', 'users'] as $table) {
            $schema->drop($table);
        }
    }
};
