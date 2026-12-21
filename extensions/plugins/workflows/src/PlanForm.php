<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Extension\Api\PluginContext;

/**
 * Reads and checks a review plan from the plan form (ADR-035).
 *
 * @phpstan-import-type Plan from Store
 * @phpstan-import-type Level from Store
 */
final readonly class PlanForm
{
    public const int MAX_LEVELS = 5;
    public const int MAX_HOURS = 720;
    public const int USERS = 500;

    public function __construct(private PluginContext $context) {}

    /**
     * An empty plan with one level.
     *
     * @return Plan
     */
    public static function blank(): array
    {
        return [
            'id' => 0, 'uuid' => '', 'type' => '', 'section' => null, 'section_title' => null, 'language' => null,
            'levels' => [self::level()], 'escalation' => [], 'allow_owner' => false, 'allow_repeat' => false,
        ];
    }

    /**
     * @return Level
     */
    public static function level(): array
    {
        return ['name' => [], 'reviewers' => [], 'required' => 1, 'hours' => 48];
    }

    /**
     * The plan as the form posted it (not yet checked).
     *
     * @param array<mixed> $body
     * @param Plan $plan the stored plan, or blank()
     *
     * @return Plan
     */
    public function read(array $body, array $plan): array
    {
        $plan['type'] = self::text($body['type'] ?? null, 64);
        $language = self::text($body['language'] ?? null, 12);
        $plan['language'] = $language === '' ? null : $language;
        $section = self::text($body['section'] ?? null, 36);
        $plan['section'] = $section === '' ? null : $section;
        $levels = [];
        foreach (array_slice(is_array($body['levels'] ?? null) ? array_values($body['levels']) : [], 0, self::MAX_LEVELS + 1) as $input) {
            if (!is_array($input)) {
                continue;
            }
            $names = [];
            foreach ($this->context->site()->languages as $code) {
                $name = self::text(is_array($input['name'] ?? null) ? $input['name'][$code] ?? null : null, 100);
                if ($name !== '') {
                    $names[$code] = $name;
                }
            }
            $levels[] = [
                'name' => $names,
                'reviewers' => self::list($input['reviewers'] ?? null),
                'required' => self::number($input['required'] ?? null, 1),
                'hours' => self::number($input['hours'] ?? null, 48),
            ];
        }
        $plan['levels'] = $levels;
        $plan['escalation'] = self::list($body['escalation'] ?? null);
        $plan['allow_owner'] = ($body['allow_owner'] ?? null) === '1';
        $plan['allow_repeat'] = ($body['allow_repeat'] ?? null) === '1';

        return $plan;
    }

    /**
     * Errors by field ("type", "levels.0.reviewers", ...), as translation keys.
     *
     * @param Plan $plan
     * @param list<array{key: string, name: array<string, string>, hierarchical: bool, review: bool}> $types
     * @param list<array{uuid: string, group: string, title: string, depth: int}> $sections
     * @param list<Plan> $others the other stored plans
     *
     * @return array<string, string>
     */
    public function errors(array $plan, array $types, array $sections, array $others): array
    {
        $errors = [];
        $type = null;
        foreach ($types as $candidate) {
            if ($candidate['key'] === $plan['type']) {
                $type = $candidate;
            }
        }
        if ($type === null || !$type['review']) {
            $errors['type'] = 'workflows.error.type';
        }
        if ($plan['language'] !== null && !in_array($plan['language'], $this->context->site()->languages, true)) {
            $errors['language'] = 'workflows.error.language';
        }
        if ($plan['section'] !== null && !in_array($plan['section'], array_column($sections, 'group'), true)) {
            $errors['section'] = 'workflows.error.section';
        }
        $active = array_column($this->context->users()->search('', self::USERS), 'uuid');
        if ($plan['levels'] === [] || count($plan['levels']) > self::MAX_LEVELS) {
            $errors['levels'] = 'workflows.error.levels';
        }
        foreach ($plan['levels'] as $i => $level) {
            if ($level['reviewers'] === []) {
                $errors["levels.$i.reviewers"] = 'workflows.error.reviewers';
            } elseif (array_diff($level['reviewers'], $active) !== []) {
                $errors["levels.$i.reviewers"] = 'workflows.error.inactive';
            } elseif ($level['required'] < 1 || $level['required'] > count($level['reviewers'])) {
                $errors["levels.$i.required"] = 'workflows.error.required';
            }
            if ($level['hours'] < 1 || $level['hours'] > self::MAX_HOURS) {
                $errors["levels.$i.hours"] = 'workflows.error.hours';
            }
        }
        if (array_diff($plan['escalation'], $active) !== []) {
            $errors['escalation'] = 'workflows.error.inactive';
        }
        foreach ($others as $other) {
            if ($other['uuid'] !== $plan['uuid'] && $other['type'] === $plan['type'] && $other['section'] === $plan['section'] && $other['language'] === $plan['language']) {
                $errors['type'] = 'workflows.error.duplicate';
            }
        }

        return $errors;
    }

    /**
     * Reviewers who could not publish items of the type (a warning only:
     * the core's permission check still applies to them).
     *
     * @param Plan $plan
     *
     * @return list<string> display names
     */
    public function powerless(array $plan): array
    {
        $names = [];
        $users = $this->context->users();
        foreach ($plan['levels'] as $level) {
            foreach ($level['reviewers'] as $uuid) {
                if (!$users->holds($uuid, 'content.' . $plan['type'] . '.publish_any')) {
                    $names[$uuid] = $users->find($uuid)['display_name'] ?? $uuid;
                }
            }
        }

        return array_values($names);
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    private static function number(mixed $value, int $default): int
    {
        return is_string($value) && preg_match('/^\d{1,4}$/D', trim($value)) === 1 ? (int) trim($value) : (is_string($value) && trim($value) === '' ? $default : 0);
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        $uuids = [];
        foreach (is_array($value) ? array_slice($value, 0, self::USERS) : [] as $uuid) {
            if (is_string($uuid) && preg_match(Store::UUID, $uuid) === 1) {
                $uuids[$uuid] = $uuid;
            }
        }

        return array_values($uuids);
    }
}
