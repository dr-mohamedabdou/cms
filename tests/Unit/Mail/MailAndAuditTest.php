<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Mail;

use Cms\Audit\AuditChain;
use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailMessage;
use Cms\Foundation\Config\ConfigException;
use Cms\Mail\LogMailer;
use Cms\Mail\MailerFactory;
use Cms\Mail\SymfonyMailer;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MailMessage::class)]
#[CoversClass(MailerFactory::class)]
#[CoversClass(AuditChain::class)]
final class MailAndAuditTest extends TestCase
{
    public function testHeaderInjectionIsRefused(): void
    {
        foreach ([['x@example.com', "Hi\r\nBcc: victim@example.com"], ['not an address', 'Hi'], ["x@example.com\nBcc: y@example.com", 'Hi']] as [$to, $subject]) {
            try {
                new MailMessage($to, $subject, 'body');
                self::fail('Expected rejection');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTransportsAreChosenFromTheDsnAndTheLogTransportIsRefusedInProduction(): void
    {
        self::assertInstanceOf(LogMailer::class, TestApplication::create(['mail' => ['dsn' => 'log://default']])->make(MailerInterface::class));
        self::assertInstanceOf(SymfonyMailer::class, TestApplication::create(['mail' => ['dsn' => 'null://null']])->make(MailerInterface::class));

        $this->expectException(ConfigException::class);
        try {
            TestApplication::create(['app' => ['env' => 'production'], 'mail' => ['dsn' => 'log://default']])->make(MailerInterface::class);
        } catch (\Throwable $e) {
            throw $e->getPrevious() instanceof ConfigException ? $e->getPrevious() : $e;
        }
    }

    public function testCanonicalJsonIgnoresKeyOrderAndFormatting(): void
    {
        self::assertSame(
            AuditChain::canonicalJson('{"b":1,"a":{"y":[3,1],"x":"ع"}}'),
            AuditChain::canonicalJson('{ "a" : { "x" : "\\u0639", "y" : [3, 1] }, "b" : 1 }'),
        );
        self::assertSame('{"a":[2,1],"b":1.0}', AuditChain::canonicalJson('{"b":1.0,"a":[2,1]}'), 'List order is kept');

        $row = ['uuid' => random_bytes(16), 'action' => 'x.y', 'context' => '{}'];
        self::assertNotSame(AuditChain::hash(AuditChain::GENESIS, $row), AuditChain::hash(AuditChain::GENESIS, ['action' => 'x.z'] + $row));
        self::assertNotSame(AuditChain::hash(AuditChain::GENESIS, $row), AuditChain::hash(str_repeat("\1", 32), $row), 'The previous hash is part of the chain');
    }
}
