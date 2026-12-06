<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\AuthenticationService;
use Cms\Auth\LoginResult;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sign-in, second factor and sign-out pages.
 */
final readonly class LoginController
{
    public function __construct(private AuthPage $page, private AuthenticationService $auth) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getAttribute(RequestAttribute::USER) !== null) {
            return $this->page->redirect($request, $this->page->next($request));
        }
        $notice = $request->getQueryParams()['notice'] ?? null;

        return $this->page->render($request, 'auth/login.html.twig', [
            'next' => $this->page->next($request, ''),
            'notice' => is_string($notice) && in_array($notice, ['logged_out', 'password_reset', 'invite_accepted'], true) ? $notice : null,
        ]);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $email = trim($this->page->input($request, 'email'));
        $result = $this->auth->attempt($this->page->session($request), $email, $this->page->input($request, 'password'));
        $next = $this->page->next($request, '');

        return match ($result) {
            LoginResult::Success => $this->page->redirect($request, $next !== '' ? $next : '/admin'),
            LoginResult::TwoFactorRequired => $this->page->redirect($request, '/login/2fa' . ($next !== '' ? '?next=' . rawurlencode($next) : '')),
            LoginResult::Failed => $this->page->render($request, 'auth/login.html.twig', [
                'next' => $next, 'values' => ['email' => $email], 'errors' => ['_form' => 'login.error.failed'],
            ], 422),
            LoginResult::Throttled => $this->page->render($request, 'auth/login.html.twig', [
                'next' => $next, 'values' => ['email' => $email], 'errors' => ['_form' => 'login.error.throttled'],
            ], 429),
        };
    }

    public function showSecondFactor(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->auth->pendingTwoFactorUser($this->page->session($request)) === null) {
            return $this->page->redirect($request, '/login');
        }

        return $this->page->render($request, 'auth/two_factor.html.twig', ['next' => $this->page->next($request, '')]);
    }

    public function submitSecondFactor(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->page->session($request);
        $next = $this->page->next($request, '');
        $result = $this->auth->attemptSecondFactor($session, $this->page->input($request, 'code'));

        return match ($result) {
            LoginResult::Success => $this->page->redirect($request, $next !== '' ? $next : '/admin'),
            LoginResult::Failed => $this->auth->pendingTwoFactorUser($session) === null
                ? $this->page->redirect($request, '/login')
                : $this->page->render($request, 'auth/two_factor.html.twig', ['next' => $next, 'errors' => ['code' => 'two_factor.error.invalid_code']], 422),
            LoginResult::Throttled => $this->page->render($request, 'auth/login.html.twig', ['next' => $next, 'errors' => ['_form' => 'login.error.throttled']], 429),
            LoginResult::TwoFactorRequired => throw new \LogicException('Unexpected result.'),
        };
    }

    public function logout(ServerRequestInterface $request): ResponseInterface
    {
        $this->auth->logout($this->page->session($request));

        return $this->page->redirect($request, '/login?notice=logged_out');
    }
}
