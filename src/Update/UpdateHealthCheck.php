<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Foundation\Version;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Fails while an update waits to be finished (the site stays in
 * maintenance mode until it is); otherwise reports the version.
 *
 * @internal
 */
final readonly class UpdateHealthCheck implements HealthCheckInterface
{
    public function __construct(private DirectorySwapper $swapper) {}

    public function name(): string
    {
        return 'updates';
    }

    public function check(): CheckResult
    {
        $staged = UpdateState::fromFile($this->swapper->workRoot() . '/state.json');
        if ($staged !== null) {
            return CheckResult::fail($this->name(), 'unfinished', ['version' => $staged->to]);
        }

        return CheckResult::ok($this->name(), 'ok', ['version' => Version::CORE], Version::CORE);
    }
}
