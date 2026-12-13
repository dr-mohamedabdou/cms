<?php

declare(strict_types=1);

namespace Cms\Admin\Http\System;

use Cms\Admin\Http\AdminPage;
use Cms\Backup\Backup;
use Cms\Backup\BackupException;
use Cms\Backup\BackupHealthCheck;
use Cms\Backup\BackupService;
use Cms\Backup\BackupSettings;
use Cms\Backup\RestoreService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * System → Backups (ADR-030): take, download, delete, import and restore
 * backups, and the schedule. Everything but the list and taking a backup
 * needs a recent password.
 */
final readonly class BackupController
{
    private const string PATH = '/admin/system/backups';

    public function __construct(
        private AdminPage $page,
        private BackupService $backups,
        private RestoreService $restore,
        private BackupSettings $settings,
        private BackupHealthCheck $check,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->list($request);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $values = ['type' => $this->page->input($request, 'type'), 'note' => $this->page->input($request, 'note')];
        $passphrase = $this->page->input($request, 'passphrase');
        $errors = [];
        if (!in_array($values['type'], Backup::TYPES, true)) {
            $errors['type'] = 'validation.invalid';
        }
        if ($passphrase !== '' && mb_strlen($passphrase) < BackupSettings::MIN_PASSPHRASE) {
            $errors['passphrase'] = 'validation.backups.passphrase';
        }
        if ($passphrase !== '' && !hash_equals($passphrase, $this->page->input($request, 'passphrase_confirm'))) {
            $errors['passphrase_confirm'] = 'validation.backups.passphrase_confirm';
        }
        if (mb_strlen($values['note']) > 255) {
            $errors['note'] = 'validation.too_long';
        }
        if ($errors !== []) {
            return $this->list($request, $values, $errors, 422);
        }
        try {
            $backup = $this->backups->create($values['type'], Backup::MANUAL, $passphrase === '' ? null : $passphrase, false, $values['note'] === '' ? null : $values['note']);
        } catch (BackupException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);

            return $this->page->redirect($request, self::PATH);
        }
        $this->page->flash($request, 'success', $backup->encrypted ? 'backups.created_encrypted' : 'backups.created');

        return $this->page->redirect($request, self::PATH);
    }

    public function settings(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $values = [
            'schedule' => $this->page->input($request, 'schedule'),
            'scheduled_type' => $this->page->input($request, 'scheduled_type'),
            'keep' => $this->page->input($request, 'keep'),
        ];
        $passphrase = match ($this->page->input($request, 'scheduled_encryption')) {
            'set' => $this->page->input($request, 'scheduled_passphrase'),
            'remove' => '',
            default => null,
        };
        if ($passphrase !== null && $passphrase === '' && $this->page->input($request, 'scheduled_encryption') === 'set') {
            return $this->list($request, $values, ['scheduled_passphrase' => 'validation.backups.passphrase'], 422);
        }
        try {
            $this->settings->save($values['schedule'], $values['scheduled_type'], $values['keep'], $passphrase);
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors as $field => $error) {
                $errors[match ($field) {
                    'type' => 'scheduled_type',
                    'passphrase' => 'scheduled_passphrase',
                    default => $field,
                }] = $error;
            }

            return $this->list($request, $values, $errors, 422);
        }
        $this->page->flash($request, 'success', 'backups.settings_saved');

        return $this->page->redirect($request, self::PATH);
    }

    public function download(ServerRequestInterface $request): ResponseInterface
    {
        $backup = $this->find($request);
        if (($sudo = $this->page->requireSudo($request, self::PATH . '/' . $backup->uuid . '/download')) !== null) {
            return $sudo;
        }
        $path = $this->backups->path($backup);
        $handle = $backup->succeeded() && is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new NotFoundHttpException();
        }

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $backup->location . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody($this->streams->createStreamFromResource($handle));
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $backup = $this->find($request);
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        try {
            $this->backups->delete($backup);
            $this->page->flash($request, 'success', 'backups.deleted');
        } catch (BackupException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);
        }

        return $this->page->redirect($request, self::PATH);
    }

    public function import(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $passphrase = $this->page->input($request, 'import_passphrase');
        try {
            $this->backups->importPlaced($this->page->input($request, 'file'), $passphrase === '' ? null : $passphrase);
            $this->page->flash($request, 'success', 'backups.imported');
        } catch (BackupException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);
        }

        return $this->page->redirect($request, self::PATH);
    }

    public function confirmRestore(ServerRequestInterface $request): ResponseInterface
    {
        $backup = $this->find($request);
        if (($sudo = $this->page->requireSudo($request, self::PATH . '/' . $backup->uuid . '/restore')) !== null) {
            return $sudo;
        }

        return $this->restorePage($request, $backup);
    }

    public function restore(ServerRequestInterface $request): ResponseInterface
    {
        $backup = $this->find($request);
        if (($sudo = $this->page->requireSudo($request, self::PATH . '/' . $backup->uuid . '/restore')) !== null) {
            return $sudo;
        }
        if ($this->page->input($request, 'confirm') !== '1') {
            return $this->restorePage($request, $backup, ['confirm' => 'validation.backups.confirm'], 422);
        }
        $passphrase = $this->page->input($request, 'passphrase');
        try {
            $this->restore->restore($backup, $passphrase === '' ? null : $passphrase, $backup->includesConfig && $this->page->input($request, 'with_config') === '1');
        } catch (BackupException $e) {
            return $this->restorePage($request, $backup, [], 422, $e);
        }
        // The sessions were restored too: the flash may not survive, so the result is in the URL.
        return $this->page->redirect($request, self::PATH . '?restored=' . $backup->uuid);
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function list(ServerRequestInterface $request, array $values = [], array $errors = [], int $status = 200): ResponseInterface
    {
        $values += [
            'type' => Backup::DATABASE,
            'note' => '',
            'schedule' => $this->settings->schedule(),
            'scheduled_type' => $this->settings->type(),
            'keep' => (string) $this->settings->keep(),
        ];

        return $this->page->render($request, 'admin/system/backups.html.twig', [
            'page_title' => 'backups.title',
            'backups' => $this->backups->list(),
            'importable' => $this->backups->importable(),
            'health' => $this->check->check(),
            'scheduled_encrypted' => $this->settings->encrypted(),
            'restored' => preg_match('/^[0-9a-f-]{36}$/D', $this->page->query($request, 'restored')) === 1 ? $this->page->query($request, 'restored') : null,
            'values' => $values,
            'errors' => $errors,
            'max_keep' => BackupSettings::MAX_KEEP,
            'min_passphrase' => BackupSettings::MIN_PASSPHRASE,
        ], $status);
    }

    /**
     * @param array<string, string> $errors
     */
    private function restorePage(ServerRequestInterface $request, Backup $backup, array $errors = [], int $status = 200, ?BackupException $failure = null): ResponseInterface
    {
        return $this->page->render($request, 'admin/system/backup-restore.html.twig', [
            'page_title' => 'backups.restore.title',
            'backup' => $backup,
            'errors' => $errors,
            'failure' => $failure,
            'values' => [],
        ], $status);
    }

    private function find(ServerRequestInterface $request): Backup
    {
        try {
            return $this->backups->require($this->page->parameter($request, 'uuid'));
        } catch (BackupException) {
            throw new NotFoundHttpException();
        }
    }
}
