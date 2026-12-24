<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;

/**
 * The stored "Was this page helpful?" answers (ADR-042): a page, yes or no,
 * a reason after a no, and the time. Nothing about the visitor is kept.
 */
final readonly class FeedbackStore
{
    public const string YES = 'yes';
    public const string NO = 'no';

    /** The reasons a visitor can give after a no, in the order offered. */
    public const array REASONS = ['out_of_date', 'unclear', 'missing_information', 'could_not_apply'];

    /**
     * How an answer is stored: one small number for the answer and its
     * reason, so the report groups on a single narrow column.
     */
    public const array OUTCOMES = ['yes' => 0, 'no' => 1, 'out_of_date' => 2, 'unclear' => 3, 'missing_information' => 4, 'could_not_apply' => 5];

    /** Answers are kept this long, then pruned by the daily task. */
    public const string KEEP = '-2 years';

    public function __construct(private PluginContext $context) {}

    /**
     * Stores an answer about a live item.
     *
     * @param array{uuid: string, type: string, language: string, title: string} $item
     */
    public function record(array $item, string $answer, string $reason): void
    {
        $now = $this->context->clock()->now();
        $db = $this->context->database();
        $db->transaction(function () use ($db, $item, $answer, $reason, $now): void {
            $page = $db->table('pages')->where('item', $item['uuid'])->first();
            $values = ['type' => $item['type'], 'language' => $item['language'], 'title' => mb_substr($item['title'], 0, 255), 'updated_at' => $now];
            if ($page === null) {
                $id = $db->table('pages')->insert(['item' => $item['uuid']] + $values);
            } else {
                $id = is_numeric($page['id'] ?? null) ? (int) $page['id'] : 0;
                if ($page['title'] !== $values['title'] || $page['language'] !== $values['language'] || $page['type'] !== $values['type']) {
                    $db->table('pages')->where('id', $id)->update($values);
                }
            }
            $db->table('answers')->insert(['page_id' => $id, 'outcome' => self::outcome($answer, $reason), 'created_at' => $now]);
        });
    }

    /** The stored number for an answer and the reason given after a no (or ''). */
    public static function outcome(string $answer, string $reason): int
    {
        if ($answer === self::NO && $reason !== '' && in_array($reason, self::REASONS, true)) {
            return self::OUTCOMES[$reason];
        }

        return $answer === self::NO ? self::OUTCOMES[self::NO] : self::OUTCOMES[self::YES];
    }

    /** Deletes answers older than two years; returns how many. */
    public function prune(): int
    {
        return $this->context->database()->table('answers')->where('created_at', '<', $this->context->clock()->now()->modify(self::KEEP))->delete();
    }

    /**
     * The reasons the site offers, from the settings, in the fixed order.
     *
     * @return list<string>
     */
    public static function reasons(PluginContext $context): array
    {
        $chosen = $context->settings()->get('reasons');
        if (!is_array($chosen)) {
            return self::REASONS;
        }

        return array_values(array_filter(self::REASONS, static fn(string $reason): bool => in_array($reason, $chosen, true)));
    }
}
