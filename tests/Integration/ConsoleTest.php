<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Console\Command\MigrateCommand;
use Cms\Console\Command\MigrateRollbackCommand;
use Cms\Console\Command\MigrateStatusCommand;
use Cms\Console\Command\RouteListCommand;
use Cms\Console\ConsoleKernel;
use Cms\Tests\Support\DatabaseTestCase;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(ConsoleKernel::class)]
#[CoversClass(MigrateCommand::class)]
#[CoversClass(MigrateRollbackCommand::class)]
#[CoversClass(MigrateStatusCommand::class)]
final class ConsoleTest extends DatabaseTestCase
{
    /**
     * @param array<string, mixed> $app
     */
    private function tester(string $command, array $app = ['env' => 'testing']): CommandTester
    {
        $config = $this->db->config();
        $application = TestApplication::create([
            'app' => $app,
            'database' => [
                'host' => $config->host,
                'port' => $config->port,
                'database' => $config->database,
                'username' => $config->username,
                'password' => $config->password,
                'prefix' => $config->prefix,
            ],
        ]);
        $console = $application->make(ConsoleKernel::class)->console();

        return new CommandTester($console->find($command));
    }

    public function testCoreMigrationsCanBeAppliedAndInspected(): void
    {
        $migrate = $this->tester('migrate');
        self::assertSame(Command::SUCCESS, $migrate->execute([]));
        // migrate also registers permissions and system roles (rbac:sync).
        $roles = $this->db->select('SELECT slug FROM ' . $this->db->quoteTable('roles') . ' WHERE is_system = 1');
        self::assertContains('super_admin', array_column($roles, 'slug'));
        self::assertNotNull($this->db->selectOne('SELECT id FROM ' . $this->db->quoteTable('permissions') . ' WHERE `key` = ?', ['admin.access']));

        $status = $this->tester('migrate:status');
        self::assertSame(Command::SUCCESS, $status->execute([]));

        self::assertSame(Command::SUCCESS, $this->tester('migrate:rollback')->execute([]));
    }

    public function testProductionRequiresForce(): void
    {
        $tester = $this->tester('migrate', ['env' => 'production', 'compile_container' => false]);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--force', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $this->tester('migrate', ['env' => 'production', 'compile_container' => false])->execute(['--force' => true]));
    }

    public function testRollbackValidatesSteps(): void
    {
        self::assertSame(Command::INVALID, $this->tester('migrate:rollback')->execute(['--steps' => '0']));
    }

    public function testRouteListShowsPermissions(): void
    {
        $tester = new CommandTester(TestApplication::create()->make(RouteListCommand::class));
        $tester->execute([]);

        self::assertStringContainsString('public', $tester->getDisplay());
        self::assertStringContainsString('FrontendController', $tester->getDisplay());
    }
}
