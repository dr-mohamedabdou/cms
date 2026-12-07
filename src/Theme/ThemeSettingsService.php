<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaRepository;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingsRegistry;
use Cms\Settings\SettingsService;
use Cms\Settings\SettingType;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * A theme's settings (ADR-027), from its manifest's schema. All values of a
 * theme are stored as one JSON setting, `theme.{slug}.values`; a value that
 * no longer fits the schema reads as its default.
 */
final readonly class ThemeSettingsService
{
    public const string COLOR = '/^#[0-9a-fA-F]{6}$/D';
    public const float MIN_CONTRAST = 4.5;
    public const string MEDIA_SUBJECT = 'theme_setting';

    public function __construct(
        private ThemeRegistry $themes,
        private SettingsService $settings,
        private SettingsRegistry $registry,
        private MediaRepository $media,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @return array<string, string|bool> setting key => value
     */
    public function values(ThemeChain $chain): array
    {
        $stored = $this->settings->get(...$this->define($chain->slug()));
        $stored = is_array($stored) ? $stored : [];
        $values = [];
        foreach ($chain->settings() as $key => $setting) {
            $value = $stored[$key] ?? null;
            $values[$key] = (is_string($value) || is_bool($value)) && $this->error($setting, $value) === null ? $value : $setting->default;
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $input setting key => submitted value
     *
     * @throws ValidationException
     */
    public function save(string $slug, array $input): void
    {
        $this->authorizer->authorize(ThemePermissions::MANAGE);
        $chain = $this->themes->chain($slug) ?? throw ValidationException::single('theme', 'validation.theme.invalid');
        $values = [];
        $errors = [];
        foreach ($chain->settings() as $key => $setting) {
            $raw = $input[$key] ?? null;
            $value = match ($setting->type) {
                'boolean' => $raw === true || $raw === '1' || $raw === 'on',
                default => is_string($raw) ? trim(str_replace(["\r\n", "\r"], "\n", $raw)) : '',
            };
            if (is_string($value) && $setting->type === 'color') {
                $value = strtolower($value);
            }
            $error = $this->error($setting, $value);
            if ($error !== null) {
                $errors[$key] = $error;
                continue;
            }
            $values[$key] = $value;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        [$namespace, $key] = $this->define($slug);
        $this->settings->setMany($namespace, [$key => $values], ThemePermissions::MANAGE);
        $media = [];
        foreach ($chain->settings() as $settingKey => $setting) {
            if ($setting->type === 'media' && is_string($values[$settingKey] ?? null) && $values[$settingKey] !== '') {
                $media[] = $values[$settingKey];
            }
        }
        $this->media->replaceUsage(self::MEDIA_SUBJECT, self::subjectId($slug), 'settings', $this->media->idsOf($media));
        $this->audit->record('theme.settings_updated', 'theme', $slug);
        $this->events->dispatch(new FrontendChanged('theme_settings'));
    }

    /**
     * WCAG contrast ratio between a colour and white.
     */
    public static function contrastWithWhite(string $hex): float
    {
        $channel = static function (string $pair): float {
            $c = hexdec($pair) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $hex = ltrim($hex, '#');
        $luminance = 0.2126 * $channel(substr($hex, 0, 2)) + 0.7152 * $channel(substr($hex, 2, 2)) + 0.0722 * $channel(substr($hex, 4, 2));

        return 1.05 / ($luminance + 0.05);
    }

    public static function subjectId(string $slug): int
    {
        return crc32($slug);
    }

    private function error(ThemeSetting $setting, string|bool $value): ?string
    {
        if ($setting->type === 'boolean') {
            return is_bool($value) ? null : 'validation.invalid';
        }
        if (!is_string($value)) {
            return 'validation.invalid';
        }

        return match ($setting->type) {
            'color' => match (true) {
                $value === '' => $setting->default === '' ? null : 'validation.required',
                preg_match(self::COLOR, $value) !== 1 => 'validation.theme.color',
                self::contrastWithWhite($value) < self::MIN_CONTRAST => 'validation.theme.contrast',
                default => null,
            },
            'select' => array_key_exists($value, $setting->options) ? null : 'validation.invalid',
            'media' => $value === '' || $this->media->existing([$value], ['image'], true) !== [] ? null : 'validation.media.reference',
            default => mb_strlen($value) > $setting->maxLength ? 'validation.too_long'
                : (preg_match('/[^\P{Cc}\n]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) === 1 ? 'validation.invalid' : null),
        };
    }

    /**
     * @return array{0: string, 1: string} settings namespace and key
     */
    private function define(string $slug): array
    {
        $namespace = 'theme.' . $slug;
        try {
            $this->registry->get($namespace, 'values');
        } catch (ValidationException) {
            $this->registry->define(new SettingDefinition($namespace, 'values', SettingType::Json, [], autoload: true));
        }

        return [$namespace, 'values'];
    }
}
