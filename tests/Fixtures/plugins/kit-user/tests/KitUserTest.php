<?php

declare(strict_types=1);

namespace KitUser\Tests;

// The test kit in tests/ is allowed; the core's internals are not.
final class KitUserTest extends \Cms\Testing\PluginTestCase
{
    public function testSomething(): void
    {
        self::assertNotSame('', \Cms\Foundation\Version::CORE);
    }
}
