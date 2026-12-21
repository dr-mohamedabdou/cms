<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Whether the search index has been built (ADR-034). Until the first build
 * has finished, visitors get the old title-and-excerpt match.
 *
 * @internal
 */
final readonly class SearchHealthCheck implements HealthCheckInterface
{
    public function __construct(private SearchState $state) {}

    public function name(): string
    {
        return 'search';
    }

    public function check(): CheckResult
    {
        $state = $this->state->get();
        if (!$state['ever_ready']) {
            return $state['status'] === SearchState::BUILDING
                ? CheckResult::warn($this->name(), 'building', ['count' => $state['documents']], $state['documents'])
                : CheckResult::warn($this->name(), 'empty');
        }

        return CheckResult::ok($this->name(), 'ok', ['count' => $state['documents']], $state['documents']);
    }
}
