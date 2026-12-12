<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Auth\Password\PasswordPolicy;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\DatabaseConfig;
use Cms\Foundation\Environment;
use Cms\Settings\CoreSettings;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;
use Cms\StarterPack\PackLoader;

/**
 * Validated installer input. Built from the web form or the CLI JSON file.
 */
final readonly class InstallRequest
{
    /** Languages the languages migration seeds (ADR-024). */
    public const array SEEDED_LANGUAGES = ['ar', 'en'];

    /**
     * @param non-empty-list<string> $languages
     */
    private function __construct(
        public DatabaseConfig $database,
        public string $siteName,
        public string $baseUrl,
        public string $defaultLanguage,
        public array $languages,
        public string $timezone,
        public Environment $environment,
        public string $adminEmail,
        public string $adminName,
        #[\SensitiveParameter]
        public string $adminPassword,
        public string $starterPack = '',
        public bool $starterPackSample = false,
    ) {}

    /**
     * Field names match the web form: db_host, db_port, db_name, db_user,
     * db_password, db_prefix, site_name, base_url, default_language,
     * languages (list), timezone, environment, admin_email, admin_name,
     * admin_password, (web form only) admin_password_confirmation, and the
     * optional starter_pack (a pack slug, '' for none) and starter_pack_sample.
     *
     * @param array<string, mixed> $input
     * @param PasswordPolicy|null $passwords checks the administrator password's strength when given
     *
     * @throws ValidationException with all field errors at once
     */
    public static function fromArray(array $input, ?PasswordPolicy $passwords = null): self
    {
        $errors = [];
        $text = static function (string $field, int $max, bool $required = true) use ($input, &$errors): string {
            $value = $input[$field] ?? '';
            if (!is_string($value) && !is_int($value)) {
                $errors[$field] = 'validation.invalid';

                return '';
            }
            $value = trim((string) $value);
            if ($required && $value === '') {
                $errors[$field] = 'validation.required';
            } elseif (mb_strlen($value) > $max || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $errors[$field] = 'validation.invalid';
            }

            return $value;
        };

        $host = $text('db_host', 255);
        $portText = $text('db_port', 5, false);
        $port = $portText === '' ? 3306 : (ctype_digit($portText) ? (int) $portText : 0);
        if ($port < 1 || $port > 65535) {
            $errors['db_port'] = 'validation.port';
        }
        $name = $text('db_name', 64);
        if ($name !== '' && preg_match('/^[A-Za-z0-9_$-]{1,64}$/D', $name) !== 1) {
            $errors['db_name'] = 'validation.db_name';
        }
        $user = $text('db_user', 80);
        $password = $input['db_password'] ?? '';
        if (!is_string($password) || strlen($password) > 255) {
            $errors['db_password'] = 'validation.invalid';
            $password = '';
        }
        $prefix = $text('db_prefix', 24, false);
        if (preg_match('/^[a-z0-9_]{0,24}$/D', $prefix) !== 1) {
            $errors['db_prefix'] = 'validation.prefix';
        }

        $site = [];
        // The languages become rows of the languages table (ADR-024), validated
        // with the same rules as the settings of the same name.
        $languageFields = [
            new SettingDefinition(CoreSettings::SITE, 'default_language', SettingType::LanguageCode, 'en'),
            new SettingDefinition(CoreSettings::SITE, 'languages', SettingType::LanguageList, ['en']),
        ];
        foreach ([...CoreSettings::definitions(), ...$languageFields] as $definition) {
            $field = match ($definition->key) {
                'name' => 'site_name',
                'active_theme' => null,
                default => $definition->key,
            };
            if ($field === null) {
                continue;
            }
            try {
                $site[$definition->key] = self::normalize($definition, $input[$field] ?? null);
            } catch (ValidationException) {
                $errors[$field] = self::fieldError($definition, $input[$field] ?? null);
            }
        }

        $languages = $site['languages'] ?? [];
        $default = $site['default_language'] ?? '';
        // Only the seeded languages; more can be added in the admin afterwards.
        if (is_array($languages) && array_filter($languages, static fn(mixed $code): bool => !in_array($code, self::SEEDED_LANGUAGES, true)) !== []) {
            $errors['languages'] = 'validation.language';
        }
        if (is_array($languages) && is_string($default) && $default !== '' && !in_array($default, $languages, true)) {
            $errors['default_language'] = 'validation.default_language';
        }

        $environment = Environment::tryFrom(is_string($input['environment'] ?? null) ? $input['environment'] : '');
        if ($environment === null || $environment === Environment::Testing) {
            $errors['environment'] = 'validation.invalid';
        }

        $adminEmail = mb_strtolower($text('admin_email', 191));
        if ($adminEmail !== '' && !isset($errors['admin_email']) && filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors['admin_email'] = 'validation.email';
        }
        $adminName = $text('admin_name', 191);
        $adminPassword = $input['admin_password'] ?? '';
        if (!is_string($adminPassword) || $adminPassword === '') {
            $errors['admin_password'] = 'validation.required';
            $adminPassword = '';
        } elseif (array_key_exists('admin_password_confirmation', $input) && $input['admin_password_confirmation'] !== $adminPassword) {
            $errors['admin_password_confirmation'] = 'password.error.mismatch';
        } elseif ($passwords !== null && ($problem = $passwords->problem($adminPassword, [$adminEmail, $adminName])) !== null) {
            $errors['admin_password'] = $problem;
        }

        $starterPack = $input['starter_pack'] ?? '';
        if (!is_string($starterPack) || ($starterPack !== '' && (preg_match(PackLoader::SLUG, $starterPack) !== 1 || strlen($starterPack) > PackLoader::MAX_SLUG))) {
            $errors['starter_pack'] = 'validation.invalid';
            $starterPack = '';
        }
        $sample = $input['starter_pack_sample'] ?? false;

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        /** These were validated above; the checks narrow their types. */
        if (!is_string($site['name'] ?? null) || !is_string($site['base_url'] ?? null) || !is_string($default) || !is_string($site['timezone'] ?? null)
            || !is_array($languages) || $environment === null) {
            throw new \LogicException('Install request normalization failed.');
        }
        $languageList = array_values(array_unique([$default, ...array_filter($languages, is_string(...))]));

        return new self(
            new DatabaseConfig($host, $port, $name, $user, $password, $prefix),
            $site['name'],
            $site['base_url'],
            $default,
            $languageList,
            $site['timezone'],
            $environment,
            $adminEmail,
            $adminName,
            $adminPassword,
            $starterPack,
            $starterPack !== '' && ($sample === true || $sample === '1' || $sample === 'on'),
        );
    }

    private static function normalize(SettingDefinition $definition, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            throw ValidationException::single($definition->key, 'validation.required');
        }

        return $definition->normalize($value);
    }

    private static function fieldError(SettingDefinition $definition, mixed $value): string
    {
        try {
            self::normalize($definition, $value);
        } catch (ValidationException $e) {
            return $e->errors[$definition->key] ?? 'validation.invalid';
        }

        return 'validation.invalid';
    }
}
