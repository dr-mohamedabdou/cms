<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Report;

use Cms\Admin\Http\Report\ReportController;
use Cms\Audit\AuditChain;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Console\ConsoleKernel;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Report\Command\ReportExportCommand;
use Cms\Report\Export\CsvWriter;
use Cms\Report\Reports\AuditReport;
use Cms\Report\Reports\UserActivityReport;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Phase 17 exit criteria 2 and 3 (ADR-036): the user activity and audit
 * reports, the admin screens and exports over HTTP (permission, sudo,
 * streaming, audited), an audit export whose hash chain verifies offline,
 * and the report:export console command.
 */
#[CoversClass(UserActivityReport::class)]
#[CoversClass(AuditReport::class)]
#[CoversClass(ReportController::class)]
#[CoversClass(ReportExportCommand::class)]
final class AuditAndUsersReportTest extends ReportTestCase
{
    public function testUserActivity(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR], twoFactor: true);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $this->db->table('users')->where('id', $admin->id)->update(['last_login_at' => '2026-01-01 00:00:00.000000']);
        $this->db->table('users')->where('id', $editor->id)->update(['locked_until' => '2026-01-01 01:00:00.000000']);
        $audit = $this->service(AuditLoggerInterface::class);
        $this->clock()->set('2025-12-30 10:00:00');
        $audit->record('auth.login.succeeded', 'user', $admin->uuid);
        $audit->record('auth.login.failed', 'user', $editor->uuid);
        $this->clock()->set('2025-12-31 23:50:00');
        $audit->record('auth.login.failed', 'user', $editor->uuid);
        $audit->record('auth.account.locked', 'user', $editor->uuid);
        $this->clock()->set('2026-01-01 00:10:00');
        $this->actAs($admin);

        $result = $this->report(UserActivityReport::KEY, ['from' => '2025-12-30', 'to' => '2025-12-31']);
        self::assertSame([2, 1, 2, 1], array_map(static fn($f): int|float|null => $f->value, $result->figures));
        self::assertSame(
            [['period' => '2025-12-30', 'succeeded' => 1, 'failed' => 1, 'locked' => 0], ['period' => '2025-12-31', 'succeeded' => 0, 'failed' => 1, 'locked' => 1]],
            $this->rows($result, 'timeline'),
        );
        $roles = $this->keyed($result, 'by_role', 'role');
        self::assertSame(1, $roles['Administrator']['active']);
        self::assertSame(['Editor'], array_column($this->rows($result, 'inactive'), 'name'), 'Never signed in.');
        self::assertSame(['Editor'], array_column($this->rows($result, 'no_two_factor'), 'name'));
        self::assertSame(['Editor'], array_column($this->rows($result, 'locked_now'), 'name'));
        self::assertSame($editor->uuid, $this->rows($result, 'locked_now')[0]['uuid']);

    }

    public function testAuditExportVerifiesOfflineAndNeedsItsOwnPermissionAndSudo(): void
    {
        $this->actAs(null);
        $this->service(RoleRepository::class)->create('auditor', ['en' => 'Auditor', 'ar' => 'مدقق'], [], false, ['admin.access', 'audit.read']);
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $auditor = $this->createUser('auditor@example.test', ['auditor']);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $audit = $this->service(AuditLoggerInterface::class);
        $audit->record('content.created', 'content', 'one', ['title' => 'Ünïcode "quoted"', 'nested' => ['b' => 1, 'a' => [1.5, null]]]);
        $audit->record('content.updated', 'content', 'one');
        $audit->record('settings.updated');
        $this->clock()->advance('+1 hour');

        // The editor sees content reports only.
        $client = $this->client();
        $this->signIn($client, $editor);
        $index = (string) $client->get('/admin/reports')->getBody();
        self::assertStringContainsString('/admin/reports/content_overview', $index);
        self::assertStringNotContainsString('/admin/reports/audit', $index);
        self::assertSame(403, $client->get('/admin/reports/audit')->getStatusCode());
        self::assertSame(403, $client->get('/admin/reports/user_activity')->getStatusCode());
        self::assertSame(404, $client->get('/admin/reports/no_such_report')->getStatusCode());
        $page = $client->get('/admin/reports/content_activity?group=week');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<svg', (string) $page->getBody());
        $csv = $client->get('/admin/reports/content_overview/export?table=by_type&format=csv');
        self::assertSame(200, $csv->getStatusCode(), 'Content exports need no sudo.');
        self::assertStringStartsWith('text/csv', $csv->getHeaderLine('Content-Type'));
        self::assertStringContainsString('attachment; filename="content_overview-by_type-', $csv->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $csv->getHeaderLine('X-Content-Type-Options'));
        self::assertStringStartsWith(CsvWriter::BOM, (string) $csv->getBody());
        self::assertSame(303, $client->get('/admin/reports/content_overview/export?table=by_type&format=xml')->getStatusCode());
        self::assertSame(404, $client->get('/admin/reports/content_overview/export?table=nope&format=csv')->getStatusCode());

        // The auditor reads the audit report but may not export it.
        $client = $this->client();
        $this->signIn($client, $auditor);
        $screen = $client->get('/admin/reports/audit?action=content');
        self::assertSame(200, $screen->getStatusCode());
        self::assertStringNotContainsString('/admin/reports/audit/export', (string) $screen->getBody());
        self::assertSame(403, $client->get('/admin/reports/audit/export?table=entries&format=jsonl')->getStatusCode());

        // The administrator must confirm their password first.
        $client = $this->client();
        $this->staleSudo($client, $admin);
        $redirect = $client->get('/admin/reports/audit/export?table=entries&format=jsonl');
        self::assertSame(303, $redirect->getStatusCode());
        self::assertStringContainsString('/sudo', $redirect->getHeaderLine('Location'));
        $before = $this->db->table('audit_log')->where('action', 'report.exported')->count();
        $this->signIn($client, $admin);
        $export = $client->get('/admin/reports/audit/export?table=entries&format=jsonl');
        self::assertSame(200, $export->getStatusCode());
        self::assertStringStartsWith('application/x-ndjson', $export->getHeaderLine('Content-Type'));
        self::assertSame($before + 1, $this->db->table('audit_log')->where('action', 'report.exported')->count());

        // Every exported entry (newest first) re-hashes to its stored hash, and each links to the one before.
        $lines = array_map(self::line(...), array_values(array_filter(explode("\n", (string) $export->getBody()))));
        self::assertGreaterThanOrEqual(3, count($lines));
        $previous = null;
        foreach (array_reverse($lines) as $line) {
            self::assertTrue(self::verifies($line), 'Entry ' . self::text($line, 'action') . ' verifies.');
            if ($previous !== null) {
                self::assertSame($previous, $line['prev_hash']);
            }
            $previous = $line['hash'];
        }
        $tampered = $lines[0];
        $tampered['actor_label'] = self::text($tampered, 'actor_label') . 'x';
        self::assertFalse(self::verifies($tampered));

        // Filtering by action keeps only that action and its sub-actions.
        $filtered = $this->service(\Cms\Report\ReportService::class);
        $this->actAs($admin);
        $actions = array_column($this->rows($filtered->run(AuditReport::KEY, ['action' => 'content'], 'en')['result'], 'entries'), 'action');
        self::assertSame(['content.updated', 'content.created'], $actions, 'Newest first.');
    }

    public function testConsoleExport(): void
    {
        $audit = $this->service(AuditLoggerInterface::class);
        $audit->record('settings.updated', null, null, ['key' => '=cmd|calc']);
        $console = $this->service(ConsoleKernel::class)->console();
        $console->setAutoExit(false);
        $file = sys_get_temp_dir() . '/cms-report-' . bin2hex(random_bytes(4)) . '.csv';
        try {
            $output = new BufferedOutput();
            self::assertSame(0, $console->run(new ArrayInput(['command' => 'report:export', 'report' => 'audit', 'table' => 'entries', '--output' => $file]), $output), $output->fetch());
            $csv = (string) file_get_contents($file);
            self::assertStringStartsWith(CsvWriter::BOM, $csv);
            self::assertStringContainsString('settings.updated', $csv);
            self::assertStringContainsString('Previous hash', $csv, 'The console export has every column.');
            self::assertStringNotContainsString('report.exported', $csv, 'Its own audit entry is not in it.');
        } finally {
            @unlink($file);
        }
        $output = new BufferedOutput();
        self::assertSame(2, $console->run(new ArrayInput(['command' => 'report:export', 'report' => 'nope', 'table' => 'entries']), $output));
        self::assertSame(2, $console->run(new ArrayInput(['command' => 'report:export', 'report' => 'audit', 'table' => 'entries', '--format' => 'xml']), $output));
        self::assertSame(2, $console->run(new ArrayInput(['command' => 'report:export', 'report' => 'audit', 'table' => 'entries', '--from' => 'yesterday']), $output));
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'report.exported')->where('actor_type', 'system')->count());
    }

    /**
     * @return array<string, mixed>
     */
    private static function line(string $json): array
    {
        $line = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($line);
        $typed = [];
        foreach ($line as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function text(array $line, string $key): string
    {
        $value = $line[$key] ?? null;
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $line
     */
    private static function verifies(array $line): bool
    {
        $uuid = is_string($line['uuid']) ? hex2bin(str_replace('-', '', $line['uuid'])) : null;
        $ip = is_string($line['ip']) ? inet_pton($line['ip']) : null;
        $row = ['uuid' => $uuid, 'ip' => $ip === false ? null : $ip] + $line;
        $previous = hex2bin(is_string($line['prev_hash']) ? $line['prev_hash'] : '');

        return is_string($previous) && hash_equals(is_string($line['hash']) ? $line['hash'] : '', bin2hex(AuditChain::hash($previous, $row)));
    }

    private function staleSudo(TestClient $client, User $user): void
    {
        $now = $this->clock()->now()->getTimestamp();
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $now - 86400,
        ]);
    }
}
