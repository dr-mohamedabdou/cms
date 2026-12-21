<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Phase 16 (ADR-035): a held transition stores its label ({"key", "parameters"})
 * so the item's history can show it in the reader's language.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->table('workflow_events', static function (Blueprint $t): void {
            $t->json('detail')->nullable();
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->table('workflow_events', static function (Blueprint $t): void {
            $t->dropColumn('detail');
        });
    }
};
