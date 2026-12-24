<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Public listings (archives, the content API, plugins' query()) count and
 * page the live, public items of a type in one language. This index holds
 * every column of that condition and of the default order, so the count
 * and the search for a page's items read the index, not every item's row.
 */
return new class extends Migration {
    private const array COLUMNS = ['content_type_id', 'language_code', 'visibility', 'status', 'publish_at', 'unpublish_at', 'published_at', 'created_at'];

    public function up(Schema $schema, Connection $db): void
    {
        $schema->table('content_items', static function (Blueprint $t): void {
            $t->index(self::COLUMNS);
        });
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->table('content_items', static function (Blueprint $t): void {
            $t->dropIndex($t->indexName('idx', self::COLUMNS));
        });
    }
};
