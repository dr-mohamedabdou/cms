<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Extension\Api\Database\PluginDatabase;
use Cms\Extension\Api\PluginContext;

/**
 * The plugin's tables: forms (one language each, linked by a translation
 * group) and their submissions.
 *
 * Times are stored as UTC "Y-m-d H:i:s.u" strings.
 *
 * @phpstan-type Field array<string, mixed>
 * @phpstan-type Form array{id: int, uuid: string, group: string, language: string, title: string, status: 'open'|'closed', fields: list<Field>, settings: array<string, mixed>, updated_at: string, submissions?: int}
 * @phpstan-type Submission array{uuid: string, language: string, data: array<string, mixed>, created_at: string}
 */
final readonly class FormRepository
{
    public const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    public const int EXPORT_LIMIT = 50_000;

    private PluginDatabase $db;

    public function __construct(private PluginContext $context)
    {
        $this->db = $context->database();
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Every form, by title and language, with its number of submissions.
     *
     * @return list<Form> with "submissions" set
     */
    public function all(): array
    {
        $forms = [];
        foreach ($this->db->table('forms')->orderBy('title')->orderBy('language')->limit(1000)->get() as $row) {
            $form = self::form($row);
            $form['submissions'] = $this->db->table('submissions')->where('form_id', $form['id'])->count();
            $forms[] = $form;
        }

        return $forms;
    }

    /**
     * @return Form|null
     */
    public function find(string $uuid): ?array
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('forms')->where('uuid', $uuid)->first();

        return $row === null ? null : self::form($row);
    }

    /**
     * The form of a translation group in a language.
     *
     * @return Form|null
     */
    public function inLanguage(string $group, string $language): ?array
    {
        $row = $this->db->table('forms')->where('translation_group', $group)->where('language', $language)->first();

        return $row === null ? null : self::form($row);
    }

    /**
     * Languages a translation group has, language => uuid.
     *
     * @return array<string, string>
     */
    public function translations(string $group): array
    {
        $languages = [];
        foreach ($this->db->table('forms')->select('uuid', 'language')->where('translation_group', $group)->get() as $row) {
            $languages[self::string($row, 'language')] = self::string($row, 'uuid');
        }

        return $languages;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $settings
     */
    public function create(string $title, string $language, ?string $group, array $fields, array $settings): string
    {
        $uuid = self::uuid();
        $now = $this->now();
        $this->db->table('forms')->insert([
            'uuid' => $uuid,
            'translation_group' => $group ?? self::uuid(),
            'language' => $language,
            'title' => $title,
            'status' => 'open',
            'fields' => json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $uuid;
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $settings
     */
    public function save(int $id, string $title, string $status, array $fields, array $settings): void
    {
        $this->db->table('forms')->where('id', $id)->update([
            'title' => $title,
            'status' => $status === 'closed' ? 'closed' : 'open',
            'fields' => json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'settings' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => $this->now(),
        ]);
    }

    public function delete(int $id): void
    {
        $this->db->table('forms')->where('id', $id)->delete();
    }

    public function countSubmissions(int $formId): int
    {
        return $this->db->table('submissions')->where('form_id', $formId)->count();
    }

    /**
     * Submissions of a form, newest first.
     *
     * @return list<Submission>
     */
    public function submissions(int $formId, int $offset, int $limit): array
    {
        $rows = $this->db->table('submissions')->where('form_id', $formId)->orderBy('created_at', 'desc')->orderBy('id', 'desc')->offset($offset)->limit($limit)->get();

        return array_map(self::submission(...), $rows);
    }

    /**
     * @return Submission|null
     */
    public function findSubmission(int $formId, string $uuid): ?array
    {
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('submissions')->where('form_id', $formId)->where('uuid', $uuid)->first();

        return $row === null ? null : self::submission($row);
    }

    /**
     * @param array<string, string|list<string>> $data
     */
    public function addSubmission(int $formId, string $language, array $data): string
    {
        $uuid = self::uuid();
        $this->db->table('submissions')->insert([
            'uuid' => $uuid,
            'form_id' => $formId,
            'language' => $language,
            'data' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $this->now(),
        ]);

        return $uuid;
    }

    public function deleteSubmission(int $formId, string $uuid): int
    {
        return $this->db->table('submissions')->where('form_id', $formId)->where('uuid', $uuid)->delete();
    }

    public function deleteSubmissions(int $formId): int
    {
        return $this->db->table('submissions')->where('form_id', $formId)->delete();
    }

    /** Deletes a form's submissions older than a time; returns how many. */
    public function prune(int $formId, \DateTimeImmutable $before): int
    {
        return $this->db->table('submissions')->where('form_id', $formId)->where('created_at', '<', self::stamp($before))->delete();
    }

    /** A time as stored: UTC with microseconds. */
    public static function stamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function now(): string
    {
        return self::stamp($this->context->clock()->now());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Form
     */
    private static function form(array $row): array
    {
        return [
            'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            'uuid' => self::string($row, 'uuid'),
            'group' => self::string($row, 'translation_group'),
            'language' => self::string($row, 'language'),
            'title' => self::string($row, 'title'),
            'status' => self::string($row, 'status') === 'closed' ? 'closed' : 'open',
            'fields' => FormSchema::storedFields($row['fields'] ?? null),
            'settings' => FormSchema::storedSettings($row['settings'] ?? null),
            'updated_at' => self::string($row, 'updated_at'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Submission
     */
    private static function submission(array $row): array
    {
        $data = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;
        $values = [];
        foreach (is_array($data) ? $data : [] as $key => $value) {
            $values[(string) $key] = $value;
        }

        return [
            'uuid' => self::string($row, 'uuid'),
            'language' => self::string($row, 'language'),
            'data' => $values,
            'created_at' => self::string($row, 'created_at'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
