<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The public side of a form (ADR-033): the data the block template renders
 * (Twig function forms_form) and the submission handler
 * (POST /forms/submit/{form}).
 *
 * After a submission the visitor is sent back to the page the form was on.
 * Errors and the values typed travel in the visitor's session once; spam
 * that fails the honeypot or the minimum time gets the same success
 * message, and nothing is stored or sent.
 */
final class PublicForm
{
    public const string HONEYPOT = 'f__website';
    public const int MIN_SECONDS = 3;
    public const int MAX_ATTEMPTS = 5;
    public const int WINDOW_SECONDS = 600;

    /**
     * Twig function forms_form(uuid, language, preview): what the block
     * template needs, or null when there is no form to show.
     *
     * @return array<string, mixed>|null
     */
    public function render(PluginContext $context, mixed $uuid = null, mixed $language = null, mixed $preview = false): ?array
    {
        $language = is_string($language) && $language !== '' ? $language : $context->site()->defaultLanguage;
        $repository = new FormRepository($context);
        $form = is_string($uuid) ? $repository->find($uuid) : null;
        if ($form !== null && $form['language'] !== $language) {
            $form = $repository->inLanguage($form['group'], $language);
        }
        if ($form === null) {
            return $preview === true ? ['missing' => true, 'text' => ['missing' => $context->translate('forms.missing', [], $language)]] : null;
        }
        $formUuid = $form['uuid'];
        $prefix = 'form-' . substr($formUuid, 0, 8);
        $visitor = $context->visitor();
        $t = static fn(string $key, int $count = 0): string => $context->translate($key, ['count' => $count], $language);
        $settings = $form['settings'];
        $base = [
            'uuid' => $formUuid,
            'id' => $prefix,
            'title' => $form['title'],
            'language' => $language,
            'status_id' => $prefix . '-status',
            'errors_id' => $prefix . '-errors',
        ];

        if ($form['status'] === 'closed') {
            return $base + ['closed' => true, 'text' => ['closed' => $t('forms.closed')]];
        }
        $sent = $visitor->pull('sent.' . $formUuid) === true;
        $state = $visitor->pull('state.' . $formUuid);
        $state = is_array($state) ? $state : [];
        $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
        $values = is_array($state['values'] ?? null) ? $state['values'] : [];
        $notice = is_string($state['notice'] ?? null) ? $state['notice'] : null;
        if ($visitor->get('shown.' . $formUuid) === null) {
            $visitor->put('shown.' . $formUuid, $context->clock()->now()->getTimestamp());
        }

        $fields = [];
        $summary = [];
        foreach ($form['fields'] as $field) {
            $view = self::fieldView($field, $prefix, $values, $errors, $t);
            if ($view['error'] !== null) {
                $summary[] = ['href' => '#' . $view['focus'], 'label' => $view['label'], 'message' => $view['error']];
            }
            $fields[] = $view;
        }
        if ($notice !== null) {
            array_unshift($summary, ['href' => null, 'label' => '', 'message' => $t($notice)]);
        }
        $submit = is_string($settings['submit_label'] ?? null) && $settings['submit_label'] !== '' ? $settings['submit_label'] : $t('forms.send');
        $success = is_string($settings['success_message'] ?? null) && $settings['success_message'] !== '' ? $settings['success_message'] : $t('forms.sent');

        return $base + [
            'closed' => false,
            'sent' => $sent,
            'action' => $visitor->url('/forms/submit/' . $formUuid),
            'csrf' => $visitor->csrfToken(),
            'return' => $visitor->path() === '' ? '/' : $visitor->path(),
            'honeypot' => self::HONEYPOT,
            'fields' => $fields,
            'errors' => $summary,
            'text' => [
                'submit' => $submit,
                'success' => $success,
                'errors_title' => $t('forms.errors_title', count($summary)),
                'required' => $t('forms.required'),
                'required_note' => $t('forms.required_note'),
                'honeypot' => $t('forms.honeypot'),
                'choose' => $t('forms.choose'),
            ],
        ];
    }

    /**
     * POST /forms/submit/{form}
     */
    public function submit(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $visitor = $context->visitor();
        $form = (new FormRepository($context))->find($http->parameter($request, 'form'));
        if ($form === null) {
            return $http->html('<!DOCTYPE html><title>404</title><p>' . htmlspecialchars($context->translate('forms.missing')) . '</p>', 404);
        }
        $uuid = $form['uuid'];
        $language = $form['language'];
        $prefix = 'form-' . substr($uuid, 0, 8);
        $return = $http->input($request, 'return');
        if (preg_match('#^/(?![/\\\\])[^\s\\\\\#?]{0,1000}$#D', $return) !== 1) {
            $return = '/';
        }

        if ($form['status'] === 'closed') {
            $visitor->put('state.' . $uuid, ['notice' => 'forms.closed']);

            return $http->redirect($request, $return . '#' . $prefix);
        }
        $shown = $visitor->get('shown.' . $uuid);
        $now = $context->clock()->now()->getTimestamp();
        $spam = $http->input($request, self::HONEYPOT) !== '' || !is_int($shown) || $now - $shown < self::MIN_SECONDS;
        if ($spam) {
            $context->logger()->info('A form submission was taken for spam and dropped.', ['form' => $uuid]);
            $visitor->put('sent.' . $uuid, true);

            return $http->redirect($request, $return . '#' . $prefix . '-status');
        }
        if (!$visitor->attempt('submit.' . $uuid, self::MAX_ATTEMPTS, self::WINDOW_SECONDS)) {
            $visitor->put('state.' . $uuid, ['notice' => 'forms.too_many']);

            return $http->redirect($request, $return . '#' . $prefix . '-errors');
        }

        $fields = $form['fields'];
        $input = [];
        foreach ($fields as $field) {
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if ($key === '' || ($field['type'] ?? '') === 'paragraph') {
                continue;
            }
            $input[$key] = ($field['type'] ?? '') === 'checkboxes' ? $http->inputList($request, 'f_' . $key) : $http->input($request, 'f_' . $key);
        }
        $result = SubmissionValidator::validate($fields, $input);
        if ($result['errors'] !== []) {
            $visitor->put('state.' . $uuid, ['errors' => $result['errors'], 'values' => $result['values']]);

            return $http->redirect($request, $return . '#' . $prefix . '-errors');
        }

        (new FormRepository($context))->addSubmission($form['id'], $language, $result['values']);
        (new Notifier($context))->notify($form, $result['values']);
        $visitor->put('shown.' . $uuid, null);
        $visitor->put('sent.' . $uuid, true);

        return $http->redirect($request, $return . '#' . $prefix . '-status');
    }

    /**
     * @param array<string, mixed> $field
     * @param array<mixed> $values
     * @param array<mixed> $errors
     * @param \Closure(string, int=): string $t translates in the form's language (the int is {count})
     *
     * @return array<string, mixed>&array{label: string, error: ?string, focus: string}
     */
    private static function fieldView(array $field, string $prefix, array $values, array $errors, \Closure $t): array
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'text';
        $key = is_string($field['key'] ?? null) ? $field['key'] : '';
        $id = $prefix . '-' . str_replace('_', '-', $key);
        $error = is_string($errors[$key] ?? null) ? $t($errors[$key]) : null;
        $value = $values[$key] ?? ($type === 'checkboxes' ? [] : '');
        $options = [];
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $i => $option) {
            if (is_string($option)) {
                $options[] = [
                    'value' => $option,
                    'id' => $id . '-' . ((int) $i + 1),
                    'checked' => is_array($value) ? in_array($option, $value, true) : $value === $option,
                ];
            }
        }
        $help = is_string($field['help'] ?? null) ? $field['help'] : '';
        $choiceGroup = in_array($type, ['radio', 'checkboxes'], true);

        return [
            'type' => $type,
            'key' => $key,
            'id' => $id,
            'name' => 'f_' . $key . ($type === 'checkboxes' ? '[]' : ''),
            'label' => is_string($field['label'] ?? null) ? $field['label'] : '',
            'text' => is_string($field['text'] ?? null) ? $field['text'] : '',
            'help' => $help,
            'help_id' => $help !== '' ? $id . '-help' : null,
            'error' => $error,
            'error_id' => $error !== null ? $id . '-error' : null,
            'described' => trim(($help !== '' ? $id . '-help' : '') . ($error !== null ? ' ' . $id . '-error' : '')),
            // A choice group's summary link goes to its first option.
            'focus' => $choiceGroup && $options !== [] ? $options[0]['id'] : $id,
            'required' => ($field['required'] ?? false) === true,
            'autocomplete' => is_string($field['autocomplete'] ?? null) && $field['autocomplete'] !== '' ? $field['autocomplete'] : null,
            'input_type' => match ($type) {
                'email' => 'email',
                'tel' => 'tel',
                'url' => 'url',
                'date' => 'date',
                'number' => 'text',
                default => 'text',
            },
            'inputmode' => match ($type) {
                'number' => 'decimal',
                'tel' => 'tel',
                'email' => 'email',
                'url' => 'url',
                default => null,
            },
            'dir' => in_array($type, ['email', 'tel', 'url', 'number', 'date'], true) ? 'ltr' : 'auto',
            'min' => is_int($field['min'] ?? null) ? $field['min'] : null,
            'max' => is_int($field['max'] ?? null) ? $field['max'] : null,
            'maxlength' => match ($type) {
                'text' => is_int($field['max'] ?? null) ? $field['max'] : FormSchema::TEXT_MAX,
                'textarea' => is_int($field['max'] ?? null) ? $field['max'] : FormSchema::TEXTAREA_MAX,
                'email' => 254,
                'tel' => 32,
                'url' => 2000,
                default => null,
            },
            'value' => is_string($value) ? $value : '',
            'checked' => $value === '1',
            'options' => $options,
        ];
    }
}
