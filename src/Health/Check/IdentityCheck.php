<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Database\DatabaseConfig;
use Cms\Foundation\Config\Config;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Cms\Platform\Identity\CloneStatus;
use Cms\Platform\Identity\IdentityService;

/**
 * Whether this copy may be a clone or a move of another installation
 * (its base URL or database differs from the ones in its identity).
 *
 * @internal
 */
final readonly class IdentityCheck implements HealthCheckInterface
{
    public function __construct(private IdentityService $identities, private Config $config, private DatabaseConfig $database) {}

    public function name(): string
    {
        return 'identity';
    }

    public function check(): CheckResult
    {
        if ($this->identities->find() === null) {
            return CheckResult::fail($this->name(), 'missing');
        }
        $status = $this->identities->cloneStatus($this->config->string('app.url'), $this->database->database);

        return $status === CloneStatus::Original
            ? CheckResult::ok($this->name(), 'ok', [], $status->value)
            : CheckResult::warn($this->name(), 'possible_clone', [], $status->value);
    }
}
