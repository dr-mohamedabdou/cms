<?php

declare(strict_types=1);

namespace Cms\Admin\Http\System;

use Cms\Admin\Http\AdminPage;
use Cms\Foundation\Version;
use Cms\Update\UpdateException;
use Cms\Update\Updater;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Updates (ADR-030): check a package placed in storage/updates/,
 * apply it, finish a staged update and roll back the last one. Everything
 * but the overview needs a recent password.
 *
 * After apply() swaps the code, this request renders nothing: it only
 * redirects, so no template of the old code is compiled into the cache.
 */
final readonly class UpdateController
{
    private const string PATH = '/admin/system/updates';

    public function __construct(private AdminPage $page, private Updater $updater) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $history = $this->updater->history();
        $result = null;
        $requested = $this->page->query($request, 'update');
        foreach ($history as $record) {
            if ($record->uuid === $requested) {
                $result = $record;
            }
        }

        return $this->page->render($request, 'admin/system/updates.html.twig', [
            'page_title' => 'updates.title',
            'version' => Version::CORE,
            'staged' => $this->updater->staged(),
            'last' => $this->updater->last(),
            'packages' => $this->updater->placed(),
            'history' => $history,
            'result' => $result,
        ]);
    }

    public function check(ServerRequestInterface $request): ResponseInterface
    {
        $name = $this->page->query($request, 'package');
        if (($sudo = $this->page->requireSudo($request, self::PATH . '/check?package=' . rawurlencode($name))) !== null) {
            return $sudo;
        }
        try {
            $manifest = $this->updater->inspect($this->updater->placedPath($name));
        } catch (UpdateException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);

            return $this->page->redirect($request, self::PATH);
        }

        return $this->page->render($request, 'admin/system/update-check.html.twig', [
            'page_title' => 'updates.check.title',
            'package' => $name,
            'manifest' => $manifest,
            'version' => Version::CORE,
            'errors' => [],
            'values' => [],
        ]);
    }

    public function apply(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        if ($this->page->input($request, 'confirm') !== '1') {
            $this->page->flash($request, 'danger', 'validation.updates.confirm');

            return $this->page->redirect($request, self::PATH . '/check?package=' . rawurlencode($this->page->input($request, 'package')));
        }
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        try {
            $outcome = $this->updater->apply($this->updater->placedPath($this->page->input($request, 'package')), is_string($ip) && $ip !== '' ? $ip : null);
        } catch (UpdateException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);

            return $this->page->redirect($request, self::PATH);
        }

        return $this->page->redirect($request, self::PATH . '?update=' . $outcome->uuid);
    }

    public function finish(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        try {
            $outcome = $this->updater->finish();
        } catch (UpdateException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);

            return $this->page->redirect($request, self::PATH);
        }

        return $this->page->redirect($request, self::PATH . '?update=' . $outcome->uuid);
    }

    public function rollback(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        if ($this->page->input($request, 'confirm') !== '1') {
            $this->page->flash($request, 'danger', 'validation.updates.rollback_confirm');

            return $this->page->redirect($request, self::PATH);
        }
        try {
            $outcome = $this->updater->rollbackLast();
        } catch (UpdateException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);

            return $this->page->redirect($request, self::PATH);
        }

        return $this->page->redirect($request, self::PATH . '?update=' . $outcome->uuid);
    }
}
