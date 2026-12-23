<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Logging;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Foundation\RequestContext;
use Cms\Logging\LoggerFactory;
use Cms\Logging\RedactionProcessor;
use Cms\Logging\RequestIdProcessor;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoggerFactory::class)]
#[CoversClass(RedactionProcessor::class)]
#[CoversClass(RequestIdProcessor::class)]
final class LoggingTest extends TestCase
{
    public function testSecretsAreRedactedRecursively(): void
    {
        $redacted = RedactionProcessor::redact([
            'user' => 'alice',
            'password' => 'p',
            'nested' => ['api_key' => 'k', 'Authorization' => 'Bearer x', 'app_key' => 'z', 'cache_key' => 'ck', 'keyword' => 'ok'],
            'db' => ['token_hash' => 'h'],
        ]);

        self::assertSame('alice', $redacted['user']);
        self::assertSame(RedactionProcessor::REDACTED, $redacted['password']);
        self::assertIsArray($redacted['nested']);
        self::assertSame(RedactionProcessor::REDACTED, $redacted['nested']['api_key']);
        self::assertSame(RedactionProcessor::REDACTED, $redacted['nested']['Authorization']);
        self::assertSame(RedactionProcessor::REDACTED, $redacted['nested']['app_key']);
        self::assertSame('ok', $redacted['nested']['keyword']);
        self::assertIsArray($redacted['db']);
        self::assertSame(RedactionProcessor::REDACTED, $redacted['db']['token_hash']);
    }

    public function testFileLogsCarryRequestIdAndNeverContainInterpolatedSecrets(): void
    {
        $site = TestApplication::temporarySiteRoot();
        $paths = Paths::detect(dirname(__DIR__, 3), null, $site);
        $context = new RequestContext();
        $context->setRequestId('01JTESTREQUESTID0000000000');
        $logger = LoggerFactory::create(new Config(['logging' => ['driver' => 'file', 'level' => 'debug']]), $paths, $context);

        $logger->warning('Login failed for {user} with {password}', ['user' => 'alice', 'password' => 'hunter2']);

        $files = glob($site . '/storage/logs/cms-*.log') ?: [];
        self::assertCount(1, $files);
        $line = (string) file_get_contents($files[0]);
        self::assertStringContainsString('Login failed for alice with [REDACTED]', $line);
        self::assertStringContainsString('01JTESTREQUESTID0000000000', $line);
        self::assertStringNotContainsString('hunter2', $line);
    }
}
