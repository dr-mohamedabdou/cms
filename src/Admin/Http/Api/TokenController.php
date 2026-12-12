<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Api;

use Cms\Admin\Http\AdminPage;
use Cms\Api\ApiSettings;
use Cms\Api\Token\ApiTokenService;
use Cms\Api\Token\Scopes;
use Cms\Contracts\Validation\ValidationException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /account/tokens: the signed-in user's personal access tokens for the
 * content API. A new token is shown once, in the response that creates it.
 */
final readonly class TokenController
{
    public function __construct(
        private AdminPage $page,
        private ApiTokenService $tokens,
        private ApiSettings $settings,
        private ClockInterface $clock,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->screen($request, ['name' => '', 'expires' => '90', 'allowed_ips' => '', 'scopes' => [Scopes::CONTENT_READ]]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = [
            'name' => $this->page->input($request, 'name'),
            'expires' => $this->page->input($request, 'expires'),
            'allowed_ips' => $this->page->input($request, 'allowed_ips'),
            'scopes' => $this->page->inputList($request, 'scopes'),
        ];
        $expires = $values['expires'];
        if ($expires !== '' && preg_match('/^[0-9]{1,4}$/D', $expires) !== 1) {
            return $this->screen($request, $values, ['expires' => 'validation.api.expires'], 422);
        }
        try {
            $created = $this->tokens->create(
                $this->page->user($request),
                $values['name'],
                $values['scopes'],
                $expires === '' ? null : (int) $expires,
                preg_split('/[\s,]+/', $values['allowed_ips'], -1, PREG_SPLIT_NO_EMPTY) ?: [],
            );
        } catch (ValidationException $e) {
            return $this->screen($request, $values, $e->errors, 422);
        }

        return $this->screen($request, ['name' => '', 'expires' => '90', 'allowed_ips' => '', 'scopes' => [Scopes::CONTENT_READ]], [], 201, $created['secret']);
    }

    public function revoke(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $this->tokens->revoke($this->page->user($request), $this->page->parameter($request, 'uuid'));
            $this->page->flash($request, 'success', 'api.tokens.revoked');
        } catch (ValidationException) {
            $this->page->flash($request, 'danger', 'validation.api.token');
        }

        return $this->page->redirect($request, '/account/tokens');
    }

    /**
     * @param array{name: string, expires: string, allowed_ips: string, scopes: list<string>} $values
     * @param array<string, string> $errors
     */
    private function screen(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200, ?string $secret = null): ResponseInterface
    {
        $scopes = [];
        foreach (Scopes::ALL as $scope) {
            $scopes[] = ['value' => $scope, 'key' => Scopes::labelKey($scope)];
        }

        return $this->page->render($request, 'admin/api/tokens.html.twig', [
            'page_title' => 'api.tokens.title',
            'tokens' => $this->tokens->forUser($this->page->user($request)),
            'now' => $this->clock->now(),
            'values' => $values,
            'errors' => $errors,
            'scopes' => $scopes,
            'secret' => $secret,
            'write_enabled' => $this->settings->writeEnabled(),
            'max_days' => ApiTokenService::MAX_DAYS,
        ], $status);
    }
}
