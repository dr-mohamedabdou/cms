<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Extension;

use Cms\Extension\Api\Capability;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Regression: the extensions screen names every capability a plugin asks
 * for, so each one needs a label in both languages (scheduler and
 * search.backend once had none and showed their raw keys).
 */
#[CoversNothing]
final class CapabilityLabelsTest extends TestCase
{
    public function testEveryCapabilityHasALabelInBothLanguages(): void
    {
        foreach (['en', 'ar'] as $language) {
            $messages = require __DIR__ . '/../../../resources/lang/' . $language . '/messages.php';
            self::assertIsArray($messages);
            foreach (Capability::AVAILABLE as $capability) {
                $key = 'extensions.capability.' . str_replace('.', '_', $capability);
                self::assertArrayHasKey($key, $messages, $language . ': ' . $capability);
            }
        }
    }
}
