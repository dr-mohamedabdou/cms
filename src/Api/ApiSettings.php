<?php

declare(strict_types=1);

namespace Cms\Api;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingsService;
use Cms\Settings\SettingType;

/**
 * Settings of the content REST API (ADR-029, SECURITY.md): anonymous
 * reading is on and writing is off until an administrator enables it.
 */
final readonly class ApiSettings
{
    public const string NAMESPACE = 'core.api';
    public const int DEFAULT_RATE_LIMIT = 120;
    public const int MIN_RATE_LIMIT = 10;
    public const int MAX_RATE_LIMIT = 10000;

    public function __construct(private SettingsService $settings) {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::NAMESPACE, 'anonymous_read', SettingType::Boolean, true),
            new SettingDefinition(self::NAMESPACE, 'write_enabled', SettingType::Boolean, false),
            new SettingDefinition(self::NAMESPACE, 'rate_limit', SettingType::Integer, self::DEFAULT_RATE_LIMIT),
        ];
    }

    public function anonymousRead(): bool
    {
        return $this->settings->get(self::NAMESPACE, 'anonymous_read') !== false;
    }

    public function writeEnabled(): bool
    {
        return $this->settings->get(self::NAMESPACE, 'write_enabled') === true;
    }

    /** Requests per minute for one token or one anonymous address. */
    public function rateLimit(): int
    {
        $value = $this->settings->get(self::NAMESPACE, 'rate_limit');

        return is_int($value) ? max(self::MIN_RATE_LIMIT, min(self::MAX_RATE_LIMIT, $value)) : self::DEFAULT_RATE_LIMIT;
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function save(bool $anonymousRead, bool $writeEnabled, string $rateLimit): void
    {
        if (preg_match('/^[0-9]{1,5}$/D', $rateLimit) !== 1 || (int) $rateLimit < self::MIN_RATE_LIMIT || (int) $rateLimit > self::MAX_RATE_LIMIT) {
            throw ValidationException::single('rate_limit', 'validation.api.rate_limit');
        }
        $this->settings->setMany(self::NAMESPACE, [
            'anonymous_read' => $anonymousRead,
            'write_enabled' => $writeEnabled,
            'rate_limit' => (int) $rateLimit,
        ]);
    }
}
