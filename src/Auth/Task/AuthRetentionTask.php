<?php

declare(strict_types=1);

namespace Cms\Auth\Task;

use Cms\Auth\RateLimit\RateLimiter;
use Cms\Auth\Token\UserTokens;
use Cms\Scheduler\TaskRun;

/**
 * Daily retention (ADR-030): expired rate-limit windows, and one-time tokens
 * (password reset, invitation, e-mail check) a week after they expired or
 * were used.
 *
 * @internal
 */
final readonly class AuthRetentionTask
{
    public const int TOKEN_DAYS = 7;

    public function __construct(private RateLimiter $limits, private UserTokens $tokens) {}

    public function __invoke(TaskRun $run): string
    {
        $limits = $this->limits->prune();
        $tokens = $this->tokens->prune($run->now->modify('-' . self::TOKEN_DAYS . ' days'));

        return sprintf('%d rate limits, %d tokens removed', $limits, $tokens);
    }
}
