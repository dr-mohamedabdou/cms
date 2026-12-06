<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('widget_parts', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('widget_id');
            $t->string('label');
            $t->foreign('widget_id')->references('widgets')->onDelete('cascade');
        });
        $schema->table('widgets', static function (Blueprint $t): void {
            $t->string('color', 32)->nullable()->after('name');
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->table('widgets', static function (Blueprint $t): void {
            $t->dropColumn('color');
        });
        $schema->drop('widget_parts');
    }
};
