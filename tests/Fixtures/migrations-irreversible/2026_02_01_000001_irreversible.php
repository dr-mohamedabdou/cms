<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('ledger', static function (Blueprint $t): void {
            $t->id();
        });
    }
};
