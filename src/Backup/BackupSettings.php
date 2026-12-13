<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Contracts\Validation\ValidationException;
use Cms\Security\Crypto\Encrypter;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingsService;
use Cms\Settings\SettingType;

/**
 * Scheduled backups (ADR-030): off by default. A passphrase for scheduled
 * encrypted backups is kept encrypted with the app key.
 *
 * @internal
 */
final readonly class BackupSettings
{
    public const string NAMESPACE = 'core.backups';
    public const array SCHEDULES = ['off', 'daily', 'weekly'];
    public const int DEFAULT_KEEP = 7;
    public const int MAX_KEEP = 100;
    public const int MIN_PASSPHRASE = 12;

    public function __construct(private SettingsService $settings, private Encrypter $encrypter) {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::NAMESPACE, 'schedule', SettingType::String, 'off', 16),
            new SettingDefinition(self::NAMESPACE, 'type', SettingType::String, Backup::DATABASE, 16),
            new SettingDefinition(self::NAMESPACE, 'keep', SettingType::Integer, self::DEFAULT_KEEP),
            new SettingDefinition(self::NAMESPACE, 'passphrase', SettingType::Text, '', 2048, false),
        ];
    }

    public function schedule(): string
    {
        $value = $this->settings->get(self::NAMESPACE, 'schedule');

        return is_string($value) && in_array($value, self::SCHEDULES, true) ? $value : 'off';
    }

    public function type(): string
    {
        $value = $this->settings->get(self::NAMESPACE, 'type');

        return is_string($value) && in_array($value, Backup::TYPES, true) ? $value : Backup::DATABASE;
    }

    public function keep(): int
    {
        $value = $this->settings->get(self::NAMESPACE, 'keep');

        return is_int($value) ? max(1, min(self::MAX_KEEP, $value)) : self::DEFAULT_KEEP;
    }

    public function encrypted(): bool
    {
        return $this->settings->string(self::NAMESPACE, 'passphrase') !== '';
    }

    /** The passphrase for scheduled backups, or null when they are not encrypted. */
    public function passphrase(): ?string
    {
        $stored = $this->settings->string(self::NAMESPACE, 'passphrase');

        if ($stored === '') {
            return null;
        }
        $payload = base64_decode($stored, true);

        return $payload === false ? null : $this->encrypter->decrypt($payload);
    }

    /**
     * @param string|null $passphrase null keeps the current one, '' removes it
     *
     * @throws ValidationException
     */
    public function save(string $schedule, string $type, string $keep, #[\SensitiveParameter] ?string $passphrase): void
    {
        $errors = [];
        if (!in_array($schedule, self::SCHEDULES, true)) {
            $errors['schedule'] = 'validation.invalid';
        }
        if (!in_array($type, Backup::TYPES, true)) {
            $errors['type'] = 'validation.invalid';
        }
        if (preg_match('/^[0-9]{1,3}$/D', $keep) !== 1 || (int) $keep < 1 || (int) $keep > self::MAX_KEEP) {
            $errors['keep'] = 'validation.backups.keep';
        }
        if ($passphrase !== null && $passphrase !== '' && mb_strlen($passphrase) < self::MIN_PASSPHRASE) {
            $errors['passphrase'] = 'validation.backups.passphrase';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $values = ['schedule' => $schedule, 'type' => $type, 'keep' => (int) $keep];
        if ($passphrase !== null) {
            $values['passphrase'] = $passphrase === '' ? '' : base64_encode($this->encrypter->encrypt($passphrase));
        }
        $this->settings->setMany(self::NAMESPACE, $values, BackupPermissions::MANAGE);
    }

    /** Re-encrypts the stored passphrase (key:rotate). */
    public function reencrypt(Encrypter $encrypter): int
    {
        $stored = $this->settings->string(self::NAMESPACE, 'passphrase');
        $payload = $stored === '' ? false : base64_decode($stored, true);
        if ($payload === false || !$encrypter->needsReencryption($payload)) {
            return 0;
        }
        $this->settings->setMany(self::NAMESPACE, ['passphrase' => base64_encode($encrypter->encrypt($encrypter->decrypt($payload)))], BackupPermissions::MANAGE);

        return 1;
    }
}
