<?php

declare(strict_types=1);

namespace CmsForms;

/**
 * The shape of a form definition (ADR-033): field types, their settings and
 * the checks a definition passes before it is saved. Definitions are plain
 * arrays so they can be stored as JSON and shown in templates.
 *
 * A field: {key, type, label, help, required, autocomplete, min, max, options, text}.
 * Settings: {submit_label, success_message, recipients, reply_to, retention_days}.
 */
final class FormSchema
{
    public const array TYPES = ['text', 'email', 'tel', 'url', 'number', 'date', 'textarea', 'select', 'radio', 'checkboxes', 'consent', 'paragraph'];

    /** Types with a list of options. */
    public const array CHOICE_TYPES = ['select', 'radio', 'checkboxes'];

    /** Types whose min and max are lengths in characters. */
    public const array LENGTH_TYPES = ['text', 'textarea'];

    /** Types that take an autocomplete token. */
    public const array AUTOCOMPLETE_TYPES = ['text', 'email', 'tel', 'url', 'number', 'date', 'textarea'];

    /** The autocomplete tokens a field may use (HTML "autofill detail tokens" that make sense on a public form). */
    public const array AUTOCOMPLETE = [
        'name', 'given-name', 'family-name', 'honorific-prefix', 'organization', 'organization-title',
        'email', 'tel', 'url', 'street-address', 'address-line1', 'address-line2', 'address-level1',
        'address-level2', 'postal-code', 'country-name', 'bday', 'off',
    ];

    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/D';
    public const int MAX_FIELDS = 50;
    public const int MAX_OPTIONS = 50;
    public const int MAX_RECIPIENTS = 10;
    public const int TEXT_MAX = 200;
    public const int TEXTAREA_MAX = 5000;
    public const int PARAGRAPH_MAX = 2000;

    private function __construct() {}

    /**
     * A new field of a type, with a key not yet used.
     *
     * @param list<array<string, mixed>> $fields
     *
     * @return array<string, mixed>
     */
    public static function newField(string $type, array $fields): array
    {
        $used = array_map(static fn(array $f): string => is_string($f['key'] ?? null) ? $f['key'] : '', $fields);
        $n = count($fields) + 1;
        while (in_array('field_' . $n, $used, true)) {
            $n++;
        }

        return [
            'key' => 'field_' . $n,
            'type' => in_array($type, self::TYPES, true) ? $type : 'text',
            'label' => '',
            'help' => '',
            'required' => false,
            'autocomplete' => '',
            'min' => null,
            'max' => null,
            'options' => [],
            'text' => '',
        ];
    }

    /**
     * Reads the builder's posted fields (fields[i][…]) into definitions,
     * keeping whatever was typed so the form can be shown again.
     *
     * @return list<array<string, mixed>>
     */
    public static function fromInput(mixed $input): array
    {
        $fields = [];
        foreach (is_array($input) ? array_slice(array_values($input), 0, self::MAX_FIELDS + 1) : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $type = self::str($row['type'] ?? '');
            $options = preg_split('/\R/u', self::str($row['options'] ?? '')) ?: [];
            $fields[] = [
                'key' => trim(self::str($row['key'] ?? '')),
                'type' => in_array($type, self::TYPES, true) ? $type : 'text',
                'label' => trim(self::str($row['label'] ?? '')),
                'help' => trim(self::str($row['help'] ?? '')),
                'required' => ($row['required'] ?? '') === '1',
                'autocomplete' => trim(self::str($row['autocomplete'] ?? '')),
                'min' => self::intOrNull($row['min'] ?? ''),
                'max' => self::intOrNull($row['max'] ?? ''),
                'options' => array_values(array_filter(array_map('trim', $options), static fn(string $o): bool => $o !== '')),
                'text' => trim(str_replace("\r\n", "\n", self::str($row['text'] ?? ''))),
            ];
        }

        return $fields;
    }

    /**
     * Errors of a definition, keyed "title", "fields", "fields.{i}.{setting}"
     * or "settings.{name}", with plugin translation keys as values.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $settings
     *
     * @return array<string, string>
     */
    public static function errors(string $title, array $fields, array $settings): array
    {
        $errors = [];
        if ($title === '' || mb_strlen($title) > 191) {
            $errors['title'] = 'forms.error.title';
        }
        if (count($fields) > self::MAX_FIELDS) {
            $errors['fields'] = 'forms.error.too_many_fields';
        }
        $keys = [];
        $inputs = 0;
        foreach ($fields as $i => $field) {
            foreach (self::fieldErrors($field) as $setting => $error) {
                $errors['fields.' . $i . '.' . $setting] = $error;
            }
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if (isset($keys[$key]) && !isset($errors['fields.' . $i . '.key'])) {
                $errors['fields.' . $i . '.key'] = 'forms.error.key_taken';
            }
            $keys[$key] = true;
            if (($field['type'] ?? '') !== 'paragraph') {
                $inputs++;
            }
        }
        if ($inputs === 0 && !isset($errors['fields'])) {
            $errors['fields'] = 'forms.error.no_fields';
        }
        foreach (self::settingErrors($settings, $fields) as $name => $error) {
            $errors['settings.' . $name] = $error;
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return array<string, string>
     */
    public static function fieldErrors(array $field): array
    {
        $errors = [];
        $type = is_string($field['type'] ?? null) ? $field['type'] : '';
        $key = is_string($field['key'] ?? null) ? $field['key'] : '';
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            $errors['key'] = 'forms.error.key';
        }
        if (!in_array($type, self::TYPES, true)) {
            $errors['type'] = 'forms.error.type';

            return $errors;
        }
        if ($type === 'paragraph') {
            $text = is_string($field['text'] ?? null) ? $field['text'] : '';
            if ($text === '' || mb_strlen($text) > self::PARAGRAPH_MAX) {
                $errors['text'] = 'forms.error.paragraph';
            }

            return $errors;
        }
        $label = is_string($field['label'] ?? null) ? $field['label'] : '';
        if ($label === '' || mb_strlen($label) > 200) {
            $errors['label'] = 'forms.error.label';
        }
        $help = is_string($field['help'] ?? null) ? $field['help'] : '';
        if (mb_strlen($help) > 300) {
            $errors['help'] = 'forms.error.help';
        }
        $autocomplete = is_string($field['autocomplete'] ?? null) ? $field['autocomplete'] : '';
        if ($autocomplete !== '' && (!in_array($type, self::AUTOCOMPLETE_TYPES, true) || !in_array($autocomplete, self::AUTOCOMPLETE, true))) {
            $errors['autocomplete'] = 'forms.error.autocomplete';
        }
        $min = $field['min'] ?? null;
        $max = $field['max'] ?? null;
        if (in_array($type, self::LENGTH_TYPES, true)) {
            $limit = $type === 'text' ? self::TEXT_MAX : self::TEXTAREA_MAX;
            if (($min !== null && (!is_int($min) || $min < 0 || $min > $limit)) || ($max !== null && (!is_int($max) || $max < 1 || $max > $limit)) || (is_int($min) && is_int($max) && $min > $max)) {
                $errors['max'] = 'forms.error.length';
            }
        } elseif ($type === 'number') {
            if (($min !== null && !is_int($min)) || ($max !== null && !is_int($max)) || (is_int($min) && is_int($max) && $min > $max)) {
                $errors['max'] = 'forms.error.range';
            }
        } elseif ($min !== null || $max !== null) {
            $errors['max'] = 'forms.error.no_limits';
        }
        if (in_array($type, self::CHOICE_TYPES, true)) {
            $options = is_array($field['options'] ?? null) ? $field['options'] : [];
            $strings = array_filter($options, 'is_string');
            $valid = $options !== [] && count($options) <= self::MAX_OPTIONS && count($strings) === count($options) && count(array_unique($strings)) === count($strings);
            foreach ($strings as $option) {
                $valid = $valid && $option !== '' && mb_strlen($option) <= 120;
            }
            if (!$valid) {
                $errors['options'] = 'forms.error.options';
            }
        }

        return $errors;
    }

    /**
     * Reads the posted form settings.
     *
     * @param array<mixed> $input
     *
     * @return array<string, mixed>
     */
    public static function settingsFromInput(array $input): array
    {
        $recipients = preg_split('/[\s,;]+/u', self::str($input['recipients'] ?? '')) ?: [];

        return [
            'submit_label' => trim(self::str($input['submit_label'] ?? '')),
            'success_message' => trim(str_replace("\r\n", "\n", self::str($input['success_message'] ?? ''))),
            'recipients' => array_values(array_unique(array_filter($recipients, static fn(string $r): bool => $r !== ''))),
            'reply_to' => trim(self::str($input['reply_to'] ?? '')),
            'retention_days' => self::intOrNull($input['retention_days'] ?? '') ?? -1,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>> $fields
     *
     * @return array<string, string>
     */
    public static function settingErrors(array $settings, array $fields): array
    {
        $errors = [];
        $submit = $settings['submit_label'] ?? '';
        if (!is_string($submit) || mb_strlen($submit) > 60) {
            $errors['submit_label'] = 'forms.error.submit_label';
        }
        $success = $settings['success_message'] ?? '';
        if (!is_string($success) || mb_strlen($success) > 500) {
            $errors['success_message'] = 'forms.error.success_message';
        }
        $recipients = is_array($settings['recipients'] ?? null) ? $settings['recipients'] : [];
        if (count($recipients) > self::MAX_RECIPIENTS) {
            $errors['recipients'] = 'forms.error.recipients';
        }
        foreach ($recipients as $recipient) {
            if (!is_string($recipient) || mb_strlen($recipient) > 254 || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
                $errors['recipients'] = 'forms.error.recipients';
            }
        }
        $replyTo = $settings['reply_to'] ?? '';
        if (!is_string($replyTo)) {
            $errors['reply_to'] = 'forms.error.reply_to';
        } elseif ($replyTo !== '') {
            $match = array_filter($fields, static fn(array $f): bool => ($f['key'] ?? null) === $replyTo && ($f['type'] ?? null) === 'email');
            if ($match === []) {
                $errors['reply_to'] = 'forms.error.reply_to';
            }
        }
        $days = $settings['retention_days'] ?? null;
        if (!is_int($days) || $days < 0 || $days > 3650) {
            $errors['retention_days'] = 'forms.error.retention';
        }

        return $errors;
    }

    /**
     * Default settings of a new form.
     *
     * @return array<string, mixed>
     */
    public static function defaultSettings(): array
    {
        return ['submit_label' => '', 'success_message' => '', 'recipients' => [], 'reply_to' => '', 'retention_days' => 365];
    }

    /**
     * A stored definition read back defensively (old or hand-edited rows).
     *
     * @return list<array<string, mixed>>
     */
    public static function storedFields(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        $fields = [];
        foreach (is_array($data) ? $data : [] as $field) {
            $clean = [];
            foreach (is_array($field) ? $field : [] as $name => $value) {
                if (is_string($name)) {
                    $clean[$name] = $value;
                }
            }
            if ($clean !== [] && self::fieldErrors($clean) === []) {
                $fields[] = $clean;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public static function storedSettings(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        $settings = self::defaultSettings();
        foreach (is_array($data) ? $data : [] as $name => $value) {
            if (is_string($name) && array_key_exists($name, $settings)) {
                $settings[$name] = $value;
            }
        }

        return $settings;
    }

    private static function str(mixed $value): string
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? $value : '';
    }

    /**
     * A whole number, null when empty, or the typed text when it is not a
     * number (kept so it can be shown again; the checks refuse it).
     */
    private static function intOrNull(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value;
        }
        $value = trim(self::str($value));
        if ($value === '') {
            return null;
        }

        return preg_match('/^-?\d{1,9}$/D', $value) === 1 ? (int) $value : mb_substr($value, 0, 20);
    }
}
