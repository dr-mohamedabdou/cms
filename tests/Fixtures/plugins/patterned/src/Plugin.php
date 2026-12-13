<?php

declare(strict_types=1);

namespace Fixture\Patterned;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Registers block patterns (ADR-032): one for every language, one per
 * language, and one that fails the save checks.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->pattern('callout', ['en' => 'Callout', 'ar' => 'تنبيه'], [
            ['type' => 'quote', 'attrs' => ['text' => 'Remember to **book ahead**.']],
        ]);
        $plugin->pattern('greeting', ['en' => 'Greeting'], [
            'en' => [['type' => 'paragraph', 'attrs' => ['text' => 'Hello']]],
            'ar' => [['type' => 'paragraph', 'attrs' => ['text' => 'مرحبًا']]],
        ]);
        $plugin->pattern('invalid', ['en' => 'Invalid'], [['type' => 'paragraph', 'attrs' => ['text' => '[x](javascript:alert(1))']]]);
    }

    public function boot(PluginContext $context): void {}
}
