<?php

declare(strict_types=1);

use Cms\Database\Connection;
use Cms\Database\Migrations\Migration;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/*
 * Languages (DATABASE_SCHEMA.md §5.3, ADR-024). Seeds Arabic and English and
 * moves the enabled and default languages out of the core.site settings,
 * where Phase 3 kept them.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $db): void
    {
        $schema->create('languages', static function (Blueprint $t): void {
            $t->string('code', 16);
            $t->string('locale', 32);
            $t->string('name', 64);
            $t->string('native_name', 64);
            $t->enum('direction', ['ltr', 'rtl']);
            $t->string('url_prefix', 16);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_enabled')->default(false);
            $t->string('date_format', 64)->nullable()->comment('ICU pattern; NULL = locale default');
            $t->enum('digits', ['latn', 'arab'])->default('latn');
            $t->enum('calendar', ['gregorian', 'islamic-umalqura'])->default('gregorian');
            $t->smallInteger('sort')->default(0);
            $t->timestamps();
            $t->primary(['code']);
            $t->unique(['url_prefix']);
        });

        $enabled = ['en'];
        $default = 'en';
        $settings = $db->quoteTable('settings');
        foreach ($db->select("SELECT `key`, `value` FROM {$settings} WHERE `namespace` = 'core.site' AND `key` IN ('languages', 'default_language')") as $row) {
            $value = json_decode(is_string($row['value'] ?? null) ? $row['value'] : 'null', true);
            if ($row['key'] === 'languages' && is_array($value)) {
                $enabled = array_values(array_filter($value, static fn(mixed $c): bool => $c === 'ar' || $c === 'en'));
            } elseif ($row['key'] === 'default_language' && ($value === 'ar' || $value === 'en')) {
                $default = $value;
            }
        }
        $enabled = array_values(array_unique([$default, ...$enabled]));

        $now = gmdate('Y-m-d H:i:s');
        $seed = [
            ['code' => 'ar', 'locale' => 'ar', 'name' => 'Arabic', 'native_name' => 'العربية', 'direction' => 'rtl', 'url_prefix' => 'ar', 'digits' => 'arab', 'sort' => 20],
            ['code' => 'en', 'locale' => 'en', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'url_prefix' => 'en', 'digits' => 'latn', 'sort' => 10],
        ];
        foreach ($seed as $language) {
            $db->table('languages')->insert($language + [
                'is_default' => $language['code'] === $default,
                'is_enabled' => in_array($language['code'], $enabled, true),
                'calendar' => 'gregorian',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $db->statement("DELETE FROM {$settings} WHERE `namespace` = 'core.site' AND `key` IN ('languages', 'default_language')");
    }

    public function down(Schema $schema, Connection $db): void
    {
        $schema->drop('languages');
    }
};
