<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Extension\Api\PluginContext;

/**
 * The hourly task (ADR-035): when a level has waited longer than its
 * reminder period, its reviewers who have not approved are reminded by
 * notification and e-mail, once per period and at most three times; one
 * period after the third reminder the plan's escalation contacts are told.
 */
final class Reminders
{
    public const int MAX = 3;

    public function run(PluginContext $context): string
    {
        $store = new Store($context);
        $now = $context->clock()->now();
        $reminded = 0;
        $escalated = 0;
        foreach ($store->openRounds() as $round) {
            $level = $round['levels'][$round['level']] ?? null;
            if ($level === null || $round['escalated']) {
                continue;
            }
            $waited = $now->getTimestamp() - Store::time($round['level_started_at'])->getTimestamp();
            $periods = intdiv(max(0, $waited), $level['hours'] * 3600);
            if ($round['reminders'] < self::MAX && $periods > $round['reminders']) {
                $told = Listeners::tell($context, $round, 'reminder', true);
                $store->reminded($round['id'], $round['reminders'] + 1, false);
                $reminded += $told;
            } elseif ($round['reminders'] >= self::MAX && $periods > self::MAX) {
                foreach ($round['escalation'] as $contact) {
                    $sent = $context->notifications()->notify($contact, 'escalated', [
                        'title' => mb_substr($round['title'], 0, 191),
                        'level' => $round['level'] + 1,
                        'levels' => count($round['levels']),
                        'hours' => $level['hours'] * (self::MAX + 1),
                    ], Listeners::link($round), true, 'warning');
                    $escalated += $sent ? 1 : 0;
                }
                $store->reminded($round['id'], $round['reminders'], true);
            }
        }

        return sprintf('%d reminder(s), %d escalation(s)', $reminded, $escalated);
    }
}
