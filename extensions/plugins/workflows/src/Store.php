<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Extension\Api\Database\PluginDatabase;
use Cms\Extension\Api\PluginContext;

/**
 * The module's tables: review plans, review rounds (one per submission,
 * with a copy of the plan's levels), approvals, and the log of the levels
 * each round passed through (for the review times report, ADR-036).
 *
 * Times are stored as UTC "Y-m-d H:i:s.u" strings.
 *
 * @phpstan-type Level array{name: array<string, string>, reviewers: list<string>, required: int, hours: int}
 * @phpstan-type Plan array{id: int, uuid: string, type: string, section: ?string, section_title: ?string, language: ?string, levels: list<Level>, escalation: list<string>, allow_owner: bool, allow_repeat: bool}
 * @phpstan-type Round array{id: int, uuid: string, item: string, title: string, type: string, language: string, plan: string, levels: list<Level>, escalation: list<string>, allow_owner: bool, allow_repeat: bool, owner: ?string, revision: ?string, revision_number: int, status: string, level: int, level_started_at: string, reminders: int, escalated: bool, created_at: string}
 */
final readonly class Store
{
    public const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    public const string OPEN = 'open';
    public const string APPROVED = 'approved';
    public const string REJECTED = 'rejected';
    public const string CLOSED = 'closed';
    public const string RESTARTED = 'restarted';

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

    public static function stamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function time(string $stamp): \DateTimeImmutable
    {
        return new \DateTimeImmutable($stamp, new \DateTimeZone('UTC'));
    }

    // Plans

    /**
     * @return list<Plan>
     */
    public function plans(): array
    {
        return array_map(self::planRow(...), $this->db->table('plans')->orderBy('type_key')->orderBy('section_title')->orderBy('language')->limit(500)->get());
    }

    /**
     * @return Plan|null
     */
    public function plan(string $uuid): ?array
    {
        if (preg_match(self::UUID, $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('plans')->where('uuid', $uuid)->first();

        return $row === null ? null : self::planRow($row);
    }

    /**
     * The plans of a content type.
     *
     * @return list<Plan>
     */
    public function plansFor(string $type): array
    {
        return array_map(self::planRow(...), $this->db->table('plans')->where('type_key', $type)->limit(500)->get());
    }

    /**
     * @param Plan $plan with any id and uuid; a new uuid is made when it is empty
     */
    public function savePlan(array $plan): string
    {
        $values = [
            'type_key' => $plan['type'],
            'section_group' => $plan['section'],
            'section_title' => $plan['section_title'] === null ? null : mb_substr($plan['section_title'], 0, 512),
            'language' => $plan['language'],
            'levels' => self::json($plan['levels']),
            'escalation' => self::json($plan['escalation']),
            'allow_owner' => $plan['allow_owner'],
            'allow_repeat' => $plan['allow_repeat'],
            'updated_at' => $this->now(),
        ];
        if ($plan['uuid'] !== '' && $this->plan($plan['uuid']) !== null) {
            $this->db->table('plans')->where('uuid', $plan['uuid'])->update($values);

            return $plan['uuid'];
        }
        $uuid = self::uuid();
        $this->db->table('plans')->insert($values + ['uuid' => $uuid, 'created_at' => $this->now()]);

        return $uuid;
    }

    public function deletePlan(string $uuid): void
    {
        $this->db->table('plans')->where('uuid', $uuid)->delete();
    }

    // Rounds

    /**
     * The open round of an item, if any.
     *
     * @return Round|null
     */
    public function openRound(string $item): ?array
    {
        $row = $this->db->table('rounds')->where('item_uuid', $item)->where('status', self::OPEN)->orderBy('id', 'desc')->first();

        return $row === null ? null : self::roundRow($row);
    }

    /**
     * @return Round|null
     */
    public function round(string $uuid): ?array
    {
        if (preg_match(self::UUID, $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('rounds')->where('uuid', $uuid)->first();

        return $row === null ? null : self::roundRow($row);
    }

    /**
     * Open rounds, the longest waiting first.
     *
     * @return list<Round>
     */
    public function openRounds(int $limit = 1000): array
    {
        return array_map(self::roundRow(...), $this->db->table('rounds')->where('status', self::OPEN)->orderBy('level_started_at')->limit($limit)->get());
    }

    /**
     * Opens a round for an item from a plan, closing any open one.
     *
     * @param Plan $plan
     */
    public function open(array $plan, string $item, string $title, string $type, string $language, ?string $owner, ?string $revision, int $revisionNumber): int
    {
        $this->closeOpen($item, self::CLOSED);
        $now = $this->now();

        $id = $this->db->table('rounds')->insert([
            'uuid' => self::uuid(),
            'item_uuid' => $item,
            'item_title' => mb_substr($title, 0, 512),
            'type_key' => $type,
            'language' => $language,
            'plan_uuid' => $plan['uuid'],
            'levels' => self::json($plan['levels']),
            'allow_owner' => $plan['allow_owner'],
            'allow_repeat' => $plan['allow_repeat'],
            'escalation' => self::json($plan['escalation']),
            'owner_uuid' => $owner,
            'revision_uuid' => $revision,
            'revision_number' => $revisionNumber,
            'status' => self::OPEN,
            'level' => 0,
            'level_started_at' => $now,
            'reminders' => 0,
            'escalated' => false,
            'notify' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->startLevel($id, 0, $now);

        return $id;
    }

    public function closeOpen(string $item, string $status): void
    {
        $ids = array_map(static fn(array $row): int => self::int($row, 'id'), $this->db->table('rounds')->select('id')->where('item_uuid', $item)->where('status', self::OPEN)->get());
        if ($ids === []) {
            return;
        }
        $now = $this->now();
        $this->db->table('rounds')->whereIn('id', $ids)->update(['status' => $status, 'updated_at' => $now]);
        $this->db->table('levels')->whereIn('round_id', $ids)->where('outcome', self::OPEN)->update(['ended_at' => $now, 'outcome' => $status]);
    }

    /**
     * Moves a round to a level (a new level restarts the reminders), for the
     * revision its approvals now apply to.
     */
    public function moveTo(int $round, int $level, ?string $revision, int $revisionNumber, ?string $title = null): void
    {
        $now = $this->now();
        $current = $this->db->table('levels')->where('round_id', $round)->where('outcome', self::OPEN)->orderBy('id', 'desc')->first();
        $this->db->table('levels')->where('round_id', $round)->where('outcome', self::OPEN)->update(['ended_at' => $now, 'outcome' => $current !== null && $level > self::int($current, 'level') ? self::APPROVED : self::RESTARTED]);
        $this->startLevel($round, $level, $now);
        $values = ['level' => $level, 'level_started_at' => $now, 'reminders' => 0, 'escalated' => false, 'notify' => true, 'revision_uuid' => $revision, 'revision_number' => $revisionNumber, 'updated_at' => $this->now()];
        if ($title !== null) {
            $values['item_title'] = mb_substr($title, 0, 512);
        }
        $this->db->table('rounds')->where('id', $round)->update($values);
    }

    /**
     * Takes the "reviewers must be told" mark off an item's open round,
     * returning the round when it was set.
     *
     * @return Round|null
     */
    public function takeNotice(string $item): ?array
    {
        $round = $this->openRound($item);
        if ($round === null || $this->db->table('rounds')->where('id', $round['id'])->where('notify', true)->update(['notify' => false]) === 0) {
            return null;
        }

        return $round;
    }

    public function reminded(int $round, int $count, bool $escalated): void
    {
        $this->db->table('rounds')->where('id', $round)->update(['reminders' => $count, 'escalated' => $escalated, 'updated_at' => $this->now()]);
        $this->db->table('levels')->where('round_id', $round)->where('outcome', self::OPEN)->update(['reminders' => $count, 'escalated' => $escalated]);
    }

    private function startLevel(int $round, int $level, string $now): void
    {
        $this->db->table('levels')->insert(['round_id' => $round, 'level' => $level, 'started_at' => $now, 'outcome' => self::OPEN, 'reminders' => 0, 'escalated' => false]);
    }

    // Approvals

    public function approve(int $round, int $level, string $user, ?string $revision): void
    {
        $this->db->table('approvals')->insert([
            'round_id' => $round,
            'level' => $level,
            'user_uuid' => $user,
            'revision_uuid' => $revision,
            'created_at' => $this->now(),
        ]);
    }

    /**
     * The approvals of a round given to a revision, level => user UUIDs.
     *
     * @return array<int, list<string>>
     */
    public function approvals(int $round, ?string $revision): array
    {
        $approvals = [];
        foreach ($this->db->table('approvals')->where('round_id', $round)->orderBy('id')->get() as $row) {
            if (($row['revision_uuid'] ?? null) !== $revision) {
                continue;
            }
            $approvals[self::int($row, 'level')][] = self::string($row, 'user_uuid');
        }

        return $approvals;
    }

    // Level log

    /**
     * The levels that started in a period, with their round, oldest first.
     *
     * @return list<array{level: int, started_at: string, ended_at: ?string, outcome: string, reminders: int, escalated: bool, round: Round}>
     */
    public function levelLog(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->db->table('levels')->where('started_at', '>=', self::stamp($from))->where('started_at', '<', self::stamp($to))->orderBy('id')->get();
        $ids = array_values(array_unique(array_map(static fn(array $row): int => self::int($row, 'round_id'), $rows)));
        $rounds = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->table('rounds')->whereIn('id', $chunk)->get() as $row) {
                $round = self::roundRow($row);
                $rounds[$round['id']] = $round;
            }
        }
        $log = [];
        foreach ($rows as $row) {
            $round = $rounds[self::int($row, 'round_id')] ?? null;
            if ($round === null) {
                continue;
            }
            $log[] = [
                'level' => self::int($row, 'level'),
                'started_at' => self::string($row, 'started_at'),
                'ended_at' => self::nullable($row, 'ended_at'),
                'outcome' => self::string($row, 'outcome'),
                'reminders' => self::int($row, 'reminders'),
                'escalated' => self::bool($row, 'escalated'),
                'round' => $round,
            ];
        }

        return $log;
    }

    /**
     * Which level a revision has reached: the first level with fewer
     * approvals than it needs (count($levels) when all are done).
     *
     * @param list<Level> $levels
     * @param array<int, list<string>> $approvals
     */
    public static function reached(array $levels, array $approvals): int
    {
        foreach ($levels as $i => $level) {
            if (count(array_unique($approvals[$i] ?? [])) < $level['required']) {
                return $i;
            }
        }

        return count($levels);
    }

    private function now(): string
    {
        return self::stamp($this->context->clock()->now());
    }

    /**
     * @param array<mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Plan
     */
    private static function planRow(array $row): array
    {
        return [
            'id' => self::int($row, 'id'),
            'uuid' => self::string($row, 'uuid'),
            'type' => self::string($row, 'type_key'),
            'section' => self::nullable($row, 'section_group'),
            'section_title' => self::nullable($row, 'section_title'),
            'language' => self::nullable($row, 'language'),
            'levels' => self::levels($row['levels'] ?? null),
            'escalation' => self::uuids($row['escalation'] ?? null),
            'allow_owner' => self::bool($row, 'allow_owner'),
            'allow_repeat' => self::bool($row, 'allow_repeat'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Round
     */
    private static function roundRow(array $row): array
    {
        return [
            'id' => self::int($row, 'id'),
            'uuid' => self::string($row, 'uuid'),
            'item' => self::string($row, 'item_uuid'),
            'title' => self::string($row, 'item_title'),
            'type' => self::string($row, 'type_key'),
            'language' => self::string($row, 'language'),
            'plan' => self::string($row, 'plan_uuid'),
            'levels' => self::levels($row['levels'] ?? null),
            'escalation' => self::uuids($row['escalation'] ?? null),
            'allow_owner' => self::bool($row, 'allow_owner'),
            'allow_repeat' => self::bool($row, 'allow_repeat'),
            'owner' => self::nullable($row, 'owner_uuid'),
            'revision' => self::nullable($row, 'revision_uuid'),
            'revision_number' => self::int($row, 'revision_number'),
            'status' => self::string($row, 'status'),
            'level' => self::int($row, 'level'),
            'level_started_at' => self::string($row, 'level_started_at'),
            'reminders' => self::int($row, 'reminders'),
            'escalated' => self::bool($row, 'escalated'),
            'created_at' => self::string($row, 'created_at'),
        ];
    }

    /**
     * Stored levels, read defensively.
     *
     * @return list<Level>
     */
    public static function levels(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : $json;
        $levels = [];
        foreach (is_array($data) ? $data : [] as $level) {
            if (!is_array($level)) {
                continue;
            }
            $names = [];
            foreach (is_array($level['name'] ?? null) ? $level['name'] : [] as $locale => $name) {
                if (is_string($locale) && is_string($name)) {
                    $names[$locale] = $name;
                }
            }
            $reviewers = self::uuids($level['reviewers'] ?? null);
            $levels[] = [
                'name' => $names,
                'reviewers' => $reviewers,
                'required' => is_int($level['required'] ?? null) ? max(1, $level['required']) : 1,
                'hours' => is_int($level['hours'] ?? null) ? max(1, $level['hours']) : 48,
            ];
        }

        return $levels;
    }

    /**
     * @return list<string>
     */
    private static function uuids(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : $json;

        return array_values(array_unique(array_filter(is_array($data) ? $data : [], static fn(mixed $v): bool => is_string($v) && preg_match(self::UUID, $v) === 1)));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function nullable(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function bool(array $row, string $key): bool
    {
        $value = $row[$key] ?? false;

        return $value === true || $value === 1 || $value === '1';
    }
}
