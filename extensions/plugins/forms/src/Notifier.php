<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Contracts\Mail\MailMessage;
use Cms\Extension\Api\PluginContext;

/**
 * The e-mail sent to a form's recipients for each submission (ADR-033):
 * plain text, every field as "Label: value". Values never reach a header.
 * A failure is logged; the submission is already stored.
 */
final readonly class Notifier
{
    public function __construct(private PluginContext $context) {}

    /**
     * @param array<string, mixed> $form
     * @param array<string, string|list<string>> $values
     *
     * @return int messages sent
     */
    public function notify(array $form, array $values): int
    {
        $settings = is_array($form['settings'] ?? null) ? $form['settings'] : [];
        $recipients = is_array($settings['recipients'] ?? null) ? array_values(array_filter($settings['recipients'], 'is_string')) : [];
        if ($recipients === []) {
            return 0;
        }
        $language = is_string($form['language'] ?? null) ? $form['language'] : $this->context->site()->defaultLanguage;
        $title = is_string($form['title'] ?? null) ? $form['title'] : '';
        $subject = $this->context->translate('forms.mail.subject', ['form' => self::oneLine($title), 'site' => self::oneLine($this->context->site()->name)], $language);
        $lines = [$this->context->translate('forms.mail.intro', ['form' => $title], $language), ''];
        foreach (is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            if (!is_array($field) || ($field['type'] ?? '') === 'paragraph' || !is_string($field['key'] ?? null)) {
                continue;
            }
            $label = is_string($field['label'] ?? null) ? $field['label'] : $field['key'];
            $value = Csv::text($values[$field['key']] ?? '');
            if (($field['type'] ?? '') === 'consent') {
                $value = $this->context->translate($value === '1' ? 'forms.yes' : 'forms.no', [], $language);
            }
            $lines[] = $label . ':' . (str_contains($value, "\n") ? "\n" . $value : ' ' . $value);
        }
        $replyTo = is_string($settings['reply_to'] ?? null) ? $settings['reply_to'] : '';
        $replyAddress = $replyTo !== '' && is_string($values[$replyTo] ?? null) && filter_var($values[$replyTo], FILTER_VALIDATE_EMAIL) !== false ? $values[$replyTo] : null;
        if ($replyAddress !== null) {
            $lines[] = '';
            $lines[] = $this->context->translate('forms.mail.reply', ['email' => $replyAddress], $language);
        }
        $text = implode("\n", $lines) . "\n";

        $sent = 0;
        foreach ($recipients as $recipient) {
            try {
                $this->context->mailer()->send(new MailMessage($recipient, $subject, $text));
                $sent++;
            } catch (\Throwable $e) {
                $this->context->logger()->warning('A form notification could not be sent.', ['form' => $form['uuid'] ?? null, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    private static function oneLine(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, 150);
    }
}
