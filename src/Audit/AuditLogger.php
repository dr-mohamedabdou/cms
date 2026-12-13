<?php

declare(strict_types=1);

namespace Cms\Audit;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Database\Connection;
use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Logging\RedactionProcessor;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;

/**
 * Writes audit entries on a dedicated connection (autocommit) under a named
 * lock, so concurrent writers never fork the hash chain and an entry is never
 * hidden inside, or rolled back with, the caller's transaction (ADR-023).
 */
final class AuditLogger implements AuditLoggerInterface
{
    public const string TABLE = 'audit_log';

    private ?Connection $connection = null;

    public function __construct(
        private readonly Connection $application,
        private readonly ActorContext $actors,
        private readonly RequestContext $request,
        private readonly IdGenerator $ids,
        private readonly ClockInterface $clock,
    ) {}

    public function record(string $action, ?string $subjectType = null, ?string $subjectId = null, array $context = []): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D', $action) !== 1 || strlen($action) > 96) {
            throw new \InvalidArgumentException(sprintf('Invalid audit action "%s".', $action));
        }
        $actor = $this->actors->actor();
        $ip = $this->request->clientIp();
        $row = [
            'uuid' => $this->ids->uuidBytes(),
            'occurred_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'actor_type' => match ($actor->type) {
                ActorType::User => 'user',
                ActorType::System => 'system',
                ActorType::Anonymous => 'anonymous',
                ActorType::Management => 'management',
            },
            'actor_id' => $actor->id,
            'actor_label' => mb_substr($actor->label, 0, 191),
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'ip' => $ip !== null ? inet_pton($ip) : null,
            'user_agent' => $this->request->userAgent(),
            'request_id' => $this->request->requestId(),
            'context' => AuditChain::canonicalJson(json_encode(RedactionProcessor::redact($context), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
        if ($row['ip'] === false) {
            $row['ip'] = null;
        }

        $db = $this->connection();
        $lock = 'cms_audit_' . $db->prefix();
        if ($db->scalar('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
            throw new \RuntimeException('Could not acquire the audit log lock.');
        }
        try {
            $previous = $db->table(self::TABLE)->select('hash')->orderBy('id', 'desc')->limit(1)->value('hash');
            $previous = is_string($previous) ? $previous : AuditChain::GENESIS;
            $row['prev_hash'] = $previous;
            $row['hash'] = AuditChain::hash($previous, $row);
            $db->table(self::TABLE)->insert($row);
        } finally {
            $db->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function connection(): Connection
    {
        return $this->connection ??= new Connection($this->application->config());
    }
}
