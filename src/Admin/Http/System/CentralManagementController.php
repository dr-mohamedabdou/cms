<?php

declare(strict_types=1);

namespace Cms\Admin\Http\System;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Management\Fingerprints;
use Cms\Management\ManagementException;
use Cms\Management\PairingService;
use Cms\Management\Scopes;
use Cms\Platform\Identity\IdentityService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Central management (ADR-030, API_DOCUMENTATION.md §4.2): create
 * a one-time pairing code, confirm a pending platform after comparing key
 * fingerprints, and unpair. Every action needs a recent password.
 */
final readonly class CentralManagementController
{
    private const string PATH = '/admin/system/management';

    public function __construct(
        private AdminPage $page,
        private PairingService $pairing,
        private IdentityService $identity,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->screen($request, null, [], ['scopes' => [Scopes::MONITOR], 'mode' => 'pull']);
    }

    public function code(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $values = ['scopes' => $this->page->inputList($request, 'scopes'), 'mode' => $this->page->input($request, 'mode')];
        try {
            $code = $this->pairing->createCode($values['scopes'], $values['mode']);
        } catch (ManagementException $e) {
            return $this->screen($request, null, [str_contains($e->key, 'mode') ? 'mode' : 'scopes' => $e->key], $values, 422);
        }

        // Shown in this response only; it is not kept anywhere it could be read again.
        return $this->screen($request, $code, [], $values);
    }

    public function withdraw(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $this->pairing->withdrawCode();
        $this->page->flash($request, 'success', 'management.code.withdrawn');

        return $this->page->redirect($request, self::PATH);
    }

    public function confirm(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        if ($this->page->input($request, 'fingerprints_match') !== '1') {
            $this->page->flash($request, 'danger', 'validation.management.fingerprints');

            return $this->page->redirect($request, self::PATH);
        }
        try {
            $peer = $this->pairing->confirm($this->page->parameter($request, 'uuid'));
            $this->page->flash($request, 'success', 'management.peer.confirmed', ['name' => $peer->name]);
        } catch (ManagementException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);
        }

        return $this->page->redirect($request, self::PATH);
    }

    public function revoke(ServerRequestInterface $request): ResponseInterface
    {
        if (($sudo = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $sudo;
        }
        $uuid = $this->page->parameter($request, 'uuid');
        $peer = $this->pairing->find($uuid);
        try {
            $this->pairing->revoke($uuid);
            $this->page->flash($request, 'success', 'management.peer.revoked', ['name' => $peer->name ?? '']);
        } catch (ManagementException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->parameters);
        }

        return $this->page->redirect($request, self::PATH);
    }

    /**
     * @param array{code: string, expires_at: \DateTimeImmutable, scopes: list<string>}|null $code
     * @param array<string, string> $errors
     * @param array<string, mixed> $values
     */
    private function screen(ServerRequestInterface $request, ?array $code, array $errors, array $values, int $status = 200): ResponseInterface
    {
        $identity = $this->identity->find();
        $locale = $this->page->locale($request);
        $peers = [];
        foreach ($this->pairing->peers() as $peer) {
            $peers[] = ['peer' => $peer, 'fingerprint' => Fingerprints::grouped($peer->keyFingerprint())];
        }
        $scopes = [];
        foreach (Scopes::ALL as $scope) {
            $scopes[] = [
                'value' => $scope,
                'label' => $this->translator->translate('management.scope.' . $scope, [], $locale),
                'hint' => $scope === Scopes::MONITOR ? null : $this->translator->translate('management.scope.later', [], $locale),
                'code' => $scope,
            ];
        }
        $modes = [];
        foreach (Scopes::MODES as $mode) {
            $modes[] = ['value' => $mode, 'label' => $this->translator->translate('management.mode.' . $mode, [], $locale)];
        }

        return $this->page->render($request, 'admin/system/management.html.twig', [
            'page_title' => 'management.title',
            'installation_fingerprint' => $identity === null ? null : Fingerprints::grouped($identity->publicKeyFingerprint()),
            'installation_uuid' => $identity?->uuid,
            'peers' => $peers,
            'revoked' => $this->pairing->revokedPeers(),
            'code' => $code,
            'code_expiry' => $code === null ? $this->pairing->codeExpiry() : null,
            'scope_options' => $scopes,
            'mode_options' => $modes,
            'values' => $values,
            'errors' => $errors,
        ], $status);
    }
}
