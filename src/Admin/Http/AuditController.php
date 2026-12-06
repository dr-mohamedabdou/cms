<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Audit\AuditReader;
use Cms\Audit\AuditVerifier;
use Cms\Contracts\I18n\TranslatorInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The audit log, read-only, with a check of the hash chain.
 */
final readonly class AuditController
{
    public function __construct(private AdminPage $page, private AuditReader $reader, private AuditVerifier $verifier, private TranslatorInterface $translator) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $filters = [
            'action' => mb_substr($this->page->query($request, 'action'), 0, 64),
            'actor' => mb_substr($this->page->query($request, 'actor'), 0, 128),
        ];
        $page = $this->page->query($request, 'page');
        $offset = (preg_match('/^\d{1,6}$/D', $page) === 1 ? max(0, (int) $page - 1) : 0) * AdminPage::PER_PAGE;
        $result = $this->reader->page($filters['action'], $filters['actor'], AdminPage::PER_PAGE, $offset);

        return $this->page->render($request, 'admin/audit/index.html.twig', [
            'page_title' => 'audit.title',
            'entries' => $result['entries'],
            'total' => $result['total'],
            'filters' => $filters,
            'pagination' => $this->page->pagination($request, $result['total'], array_filter($filters, static fn(string $v): bool => $v !== '')),
        ]);
    }

    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $result = $this->verifier->verify();
        $locale = $this->page->locale($request);

        return $this->page->render($request, 'admin/audit/verify.html.twig', [
            'page_title' => 'audit.verify.title',
            'breadcrumbs' => [['label' => $this->translator->translate('audit.title', [], $locale), 'path' => '/admin/audit'], ['label' => $this->translator->translate('audit.verify.title', [], $locale), 'path' => '']],
            'result' => $result,
        ]);
    }
}
