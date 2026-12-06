<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Audit\AuditChain;
use Cms\Audit\AuditLogger;
use Cms\Audit\AuditVerifier;
use Cms\Contracts\Auth\Actor;
use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Row;
use Cms\Database\Schema\Schema;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\RequestContext;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Security\ActorContext;
use Cms\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;

#[CoversClass(AuditLogger::class)]
#[CoversClass(AuditVerifier::class)]
#[CoversClass(AuditChain::class)]
final class AuditLogTest extends DatabaseTestCase
{
    private AuditLogger $audit;

    private AuditVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $schema = new Schema($this->db);
        $migrator = new Migrator($this->db, $schema, new MigrationRepository($this->db, $schema, new FrozenClock('2026-12-07 09:00:00')), new NullLogger());
        $migrator->addSource(new MigrationSource(MigrationSource::CORE, dirname(__DIR__, 2) . '/database/migrations'));
        $migrator->migrate();

        $actors = new ActorContext();
        $actors->set(Actor::user('0193a1b2-0000-7000-8000-000000000001', 'editor@example.com'));
        $request = new RequestContext();
        $request->setRequestId('req-1');
        $request->setClient('203.0.113.7', 'PHPUnit');
        $this->audit = new AuditLogger($this->db, $actors, $request, new IdGenerator(), new FrozenClock('2026-12-07 09:30:00'));
        $this->verifier = new AuditVerifier($this->db);
    }

    public function testEntriesFormAVerifiableChainAndSecretsAreRedacted(): void
    {
        self::assertTrue($this->verifier->verify()['valid'], 'An empty log is valid');

        $this->audit->record('auth.login.succeeded', 'user', 'u-1', ['method' => 'password', 'password' => 'hunter2-hunter2']);
        $this->audit->record('settings.updated', 'setting', 'core.site.name', ['to' => 'موقع', 'nested' => ['b' => 1, 'a' => 2]]);
        $this->audit->record('auth.logout');

        $result = $this->verifier->verify();
        self::assertTrue($result['valid'], (string) $result['reason']);
        self::assertSame(3, $result['entries']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['head']);

        $first = $this->db->table('audit_log')->orderBy('id')->first();
        self::assertNotNull($first);
        self::assertSame('user', $first['actor_type']);
        self::assertSame('editor@example.com', $first['actor_label']);
        self::assertSame('203.0.113.7', inet_ntop(Row::string($first, 'ip')));
        self::assertSame('req-1', $first['request_id']);
        self::assertStringNotContainsString('hunter2', Row::string($first, 'context'));
        self::assertSame(AuditChain::GENESIS, $first['prev_hash']);
    }

    public function testModifiedEntriesAreDetected(): void
    {
        $this->audit->record('auth.login.failed', null, null, ['reason' => 'bad_password']);
        $this->audit->record('auth.login.succeeded');
        $this->db->statement('UPDATE ' . $this->db->quoteTable('audit_log') . " SET action = 'auth.logout' WHERE action = 'auth.login.failed'");

        $result = $this->verifier->verify();
        self::assertFalse($result['valid']);
        self::assertSame(0, $result['entries']);
        self::assertSame('the entry was modified after it was written', $result['reason']);
    }

    public function testRemovedEntriesAreDetected(): void
    {
        foreach (['user.created', 'user.updated', 'user.deleted'] as $action) {
            $this->audit->record($action);
        }
        $this->db->statement('DELETE FROM ' . $this->db->quoteTable('audit_log') . " WHERE action = 'user.updated'");

        $result = $this->verifier->verify();
        self::assertFalse($result['valid']);
        self::assertSame(1, $result['entries']);
        self::assertStringContainsString('removed or reordered', (string) $result['reason']);
    }

    public function testActionNamesAreValidated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->audit->record('Not An Action');
    }
}
