<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('widgets', static function (Blueprint $t): void {
            $t->id();
            $t->uuid()->comment('public id');
            $t->string('name');
            $t->dateTime('created_at');
            $t->unique(['uuid']);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('widgets');
    }
};
