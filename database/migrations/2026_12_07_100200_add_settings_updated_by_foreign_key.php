<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Deferred from Phase 3: settings.updated_by now that users exist.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->table('settings', static function (Blueprint $t): void {
            $t->foreign('updated_by')->references('users')->onDelete('SET NULL');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->table('settings', static function (Blueprint $t): void {
            $t->dropForeign($t->indexName('fk', ['updated_by']));
        });
    }
};
