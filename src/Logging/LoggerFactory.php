<?php

declare(strict_types=1);

namespace Cms\Logging;

use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Cms\Foundation\Paths;
use Cms\Foundation\RequestContext;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NullHandler;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;

/**
 * Builds PSR-3 loggers. Configuration: config/defaults/logging.php.
 *
 * Drivers: "file" (daily rotation in storage/logs), "stderr", "null".
 */
final class LoggerFactory
{
    public static function create(Config $config, Paths $paths, RequestContext $context): LoggerInterface
    {
        return self::channel('cms', $config, $paths, $context);
    }

    public static function channel(string $channel, Config $config, Paths $paths, RequestContext $context): LoggerInterface
    {
        $logger = new Logger($channel);
        $logger->setTimezone(new \DateTimeZone('UTC'));
        $logger->pushHandler(self::handler($config, $paths));
        // Monolog runs the last-pushed processor first. Redaction must run before
        // "{placeholder}" interpolation so secrets never reach the message text.
        $logger->pushProcessor(new PsrLogMessageProcessor(removeUsedContextFields: false));
        $logger->pushProcessor(new RequestIdProcessor($context));
        $logger->pushProcessor(new RedactionProcessor());

        return $logger;
    }

    private static function level(string $name): Level
    {
        foreach (Level::cases() as $level) {
            if (strcasecmp($level->name, $name) === 0) {
                return $level;
            }
        }

        throw new ConfigException(sprintf('Unsupported logging.level "%s".', $name));
    }

    private static function handler(Config $config, Paths $paths): HandlerInterface
    {
        $level = self::level($config->string('logging.level', 'info'));

        return match ($config->string('logging.driver', 'file')) {
            'file' => new RotatingFileHandler(
                $paths->logs('cms.log'),
                $config->int('logging.days', 14),
                $level,
                true,
                0640,
            ),
            'stderr' => new StreamHandler('php://stderr', $level),
            'null' => new NullHandler(),
            default => throw new ConfigException('Unsupported logging.driver: ' . $config->string('logging.driver')),
        };
    }
}
