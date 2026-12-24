<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * "Was this page helpful?" (ADR-042), in two steps so that the page itself
 * stays in the page cache and no visitor gets a cookie unless they answer:
 * the page shows Yes and No as a GET form that changes nothing; the page
 * it leads to (with ?helpful=yes or no, never cached) asks for a reason
 * after a no and sends the answer by POST with the session's CSRF token.
 * One answer a page per visitor session, rate-limited per address. Works
 * without JavaScript.
 */
final class Feedback
{
    /** The query parameter of the first step. */
    public const string STEP = 'helpful';

    /** The public route, under /government. */
    public const string ROUTE = '/feedback';

    /** Answers allowed per address an hour. */
    public const int MAX_ATTEMPTS = 20;
    public const int WINDOW_SECONDS = 3600;

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** A site path to return to: no host, no backslash, no fragment or query. */
    private const string RETURN = '#^/(?![/\\\\])[^\s\\\\\#?]{0,1000}$#D';

    /**
     * government_feedback(attrs, language): the question, the second step,
     * or the thanks; null when the site turned it off or the block is not
     * on an item's page.
     *
     * @return array<string, mixed>|null
     */
    public function render(PluginContext $context, mixed $attrs = [], mixed $language = null): ?array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $item = is_string($attrs['item'] ?? null) ? strtolower($attrs['item']) : '';
        if (preg_match(self::UUID, $item) !== 1 || $context->settings()->get('feedback') === false) {
            return null;
        }
        $language = Display::language($context, $language);
        $visitor = $context->visitor();
        $t = static fn(string $key): string => Display::t($context, $language, $key);
        $path = $visitor->path();
        $action = $visitor->url($path === '' ? '/' : $path);
        $notice = $visitor->pull('notice.' . $item);
        $answer = $visitor->query(self::STEP);
        $step = match (true) {
            $visitor->get('answered.' . $item) === true => 'thanks',
            in_array($answer, [FeedbackStore::YES, FeedbackStore::NO], true) => 'confirm',
            default => 'ask',
        };
        $reasons = [];
        if ($step === 'confirm' && $answer === FeedbackStore::NO) {
            foreach (FeedbackStore::reasons($context) as $reason) {
                $reasons[] = ['value' => $reason, 'label' => $t('government.reason.' . $reason)];
            }
        }

        return [
            'id' => 'government-feedback',
            'step' => $step,
            'answer' => $step === 'confirm' ? $answer : '',
            'item' => $item,
            'action' => $action,
            'post' => $visitor->url('/government' . self::ROUTE),
            'return' => $path === '' ? '/' : $path,
            'csrf' => $step === 'confirm' ? $visitor->csrfToken() : '',
            'reasons' => $reasons,
            'notice' => is_string($notice) && in_array($notice, ['too_many', 'invalid'], true) ? $t('government.feedback.' . $notice) : '',
            'text' => [
                'question' => $t('government.feedback.question'),
                'yes' => $t('government.feedback.yes'),
                'no' => $t('government.feedback.no'),
                'chosen' => $t('government.feedback.chosen_' . ($step === 'confirm' ? $answer : 'yes')),
                'reason' => $t('government.feedback.reason'),
                'no_reason' => $t('government.feedback.no_reason'),
                'send' => $t('government.feedback.send'),
                'change' => $t('government.feedback.change'),
                'thanks' => $t('government.feedback.thanks'),
                'privacy' => $t('government.feedback.privacy'),
            ],
        ];
    }

    /**
     * POST /government/feedback: item, answer, reason (after a no) and the
     * path to return to. Refusals go back with a notice; nothing about the
     * visitor is stored.
     */
    public function submit(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $visitor = $context->visitor();
        $return = $http->input($request, 'return');
        if (preg_match(self::RETURN, $return) !== 1) {
            $return = '/';
        }
        $uuid = strtolower($http->input($request, 'item'));
        $back = static fn(): ResponseInterface => $http->redirect($request, $return . '#government-feedback');
        if (preg_match(self::UUID, $uuid) !== 1 || $context->settings()->get('feedback') === false) {
            return $back();
        }
        if ($visitor->get('answered.' . $uuid) === true) {
            return $back();
        }
        $answer = $http->input($request, 'answer');
        $reason = $http->input($request, 'reason');
        $item = $context->content()->live($uuid);
        $valid = $item !== null
            && in_array($answer, [FeedbackStore::YES, FeedbackStore::NO], true)
            && ($reason === '' || ($answer === FeedbackStore::NO && in_array($reason, FeedbackStore::reasons($context), true)));
        if (!$valid) {
            $visitor->put('notice.' . $uuid, 'invalid');

            return $back();
        }
        if (!$visitor->attempt('feedback', self::MAX_ATTEMPTS, self::WINDOW_SECONDS)) {
            $visitor->put('notice.' . $uuid, 'too_many');

            return $back();
        }
        (new FeedbackStore($context))->record([
            'uuid' => $uuid,
            'type' => is_string($item['type'] ?? null) ? $item['type'] : '',
            'language' => is_string($item['language'] ?? null) ? $item['language'] : '',
            'title' => is_string($item['title'] ?? null) ? $item['title'] : '',
        ], $answer, $reason);
        $visitor->put('answered.' . $uuid, true);

        return $back();
    }
}
