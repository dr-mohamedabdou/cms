<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Scheduler\Job\JobQueue;
use Cms\Settings\SettingsService;

/**
 * Full rebuilds of the search index (ADR-034), in batches through the job
 * queue so they fit shared-hosting time limits. Documents are replaced in
 * place, so search keeps answering while a rebuild runs.
 *
 * @internal
 */
final readonly class Rebuilder
{
    public const string JOB = 'search.rebuild';
    public const string PERMISSION = 'search.manage';

    public function __construct(
        private JobQueue $jobs,
        private SearchState $state,
        private BackendRegistry $backends,
        private Connection $db,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private SettingsService $settings,
    ) {}

    /**
     * Queues a rebuild unless one is already waiting or running.
     *
     * @return bool false when a rebuild was already queued
     */
    public function request(): bool
    {
        $this->authorizer->authorize(self::PERMISSION);
        if ($this->jobs->hasPending(self::JOB)) {
            return false;
        }
        $this->db->transaction(function (): void {
            $this->state->start();
            $this->jobs->push(self::JOB, ['after' => 0, 'clear' => true], maxAttempts: 5);
        });
        $this->audit->record('search.rebuild_requested', 'search', $this->backends->selected()->key());

        return true;
    }

    /**
     * Makes $key the backend that answers visitors and, when it changed,
     * queues a rebuild to fill it. The database index answers until that
     * rebuild has finished.
     *
     * @return bool false when $key was already chosen
     *
     * @throws ValidationException when no available backend has that key
     */
    public function choose(string $key): bool
    {
        $this->authorizer->authorize(self::PERMISSION);
        if (!isset($this->backends->all()[$key])) {
            throw new ValidationException(['backend' => 'validation.invalid']);
        }
        if ($this->backends->selected()->key() === $key) {
            return false;
        }
        $this->settings->setMany(SearchSettings::NAMESPACE, ['backend' => $key], self::PERMISSION);
        $this->audit->record('search.backend_chosen', 'search', $key);
        $this->request();

        return true;
    }

    public function pending(): bool
    {
        return $this->jobs->hasPending(self::JOB);
    }
}
