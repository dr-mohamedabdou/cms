<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\AuthenticationService;
use Cms\Auth\LoginResult;
use Cms\Auth\Totp\Base32;
use Cms\Auth\Totp\QrCodeSvg;
use Cms\Auth\Totp\Totp;
use Cms\Auth\TwoFactorService;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Security\Crypto\Encrypter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Re-authentication ("sudo") and the user's own two-factor settings.
 */
final readonly class AccountController
{
    private const string SESSION_SETUP_SECRET = 'auth.2fa_setup';

    public function __construct(
        private AuthPage $page,
        private AuthenticationService $auth,
        private TwoFactorService $twoFactor,
        private UserRepository $users,
        private Encrypter $encrypter,
        private SiteContext $site,
    ) {}

    public function showSudo(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'auth/sudo.html.twig', ['next' => $this->page->next($request)]);
    }

    public function submitSudo(ServerRequestInterface $request): ResponseInterface
    {
        $next = $this->page->next($request);

        return match ($this->auth->confirmPassword($this->page->session($request), $this->page->user($request), $this->page->input($request, 'password'))) {
            LoginResult::Success => $this->page->redirect($request, $next),
            LoginResult::Throttled => $this->page->render($request, 'auth/sudo.html.twig', ['next' => $next, 'errors' => ['_form' => 'login.error.throttled']], 429),
            default => $this->page->render($request, 'auth/sudo.html.twig', ['next' => $next, 'errors' => ['password' => 'sudo.error.failed']], 422),
        };
    }

    public function showTwoFactor(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->requireSudo($request)) !== null) {
            return $redirect;
        }

        return $this->twoFactorPage($request);
    }

    public function enableTwoFactor(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->requireSudo($request)) !== null) {
            return $redirect;
        }
        $session = $this->page->session($request);
        $user = $this->page->user($request);
        $secret = $this->setupSecret($request);
        try {
            $codes = $this->twoFactor->enable($user, $secret, $this->page->input($request, 'code'));
        } catch (ValidationException $e) {
            return $this->twoFactorPage($request, $e->errors, 422);
        }
        $session->remove(self::SESSION_SETUP_SECRET);
        $this->auth->refresh($session, $user);

        return $this->page->render($request, 'admin/recovery_codes.html.twig', ['codes' => $codes]);
    }

    public function disableTwoFactor(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->requireSudo($request)) !== null) {
            return $redirect;
        }
        try {
            $this->twoFactor->disable($this->page->user($request));
        } catch (ValidationException $e) {
            return $this->twoFactorPage($request, $e->errors, 422);
        }

        return $this->page->redirect($request, '/account/2fa');
    }

    public function regenerateRecoveryCodes(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->requireSudo($request)) !== null) {
            return $redirect;
        }
        try {
            $codes = $this->twoFactor->regenerateRecoveryCodes($this->page->user($request));
        } catch (ValidationException $e) {
            return $this->twoFactorPage($request, $e->errors, 422);
        }

        return $this->page->render($request, 'admin/recovery_codes.html.twig', ['codes' => $codes]);
    }

    /**
     * @param array<string, string> $errors
     */
    private function twoFactorPage(ServerRequestInterface $request, array $errors = [], int $status = 200): ResponseInterface
    {
        $user = $this->users->findById($this->page->user($request)->id) ?? $this->page->user($request);
        $context = [
            'enabled' => $user->hasTwoFactor(),
            'required' => $this->users->requiresTwoFactor($user->id),
            'errors' => $errors,
        ];
        if ($user->hasTwoFactor()) {
            $context['remaining_codes'] = $this->twoFactor->remainingRecoveryCodes($user);
        } else {
            $secret = $this->setupSecret($request);
            $context['secret'] = trim(chunk_split(Base32::encode($secret), 4, ' '));
            $context['otpauth_uri'] = Totp::uri($secret, $this->site->name, $user->email);
            $context['qr_code'] = QrCodeSvg::dataUri($context['otpauth_uri']);
        }

        return $this->page->render($request, 'admin/two_factor_setup.html.twig', $context, $status);
    }

    /**
     * The secret being set up, kept encrypted in the session until confirmed.
     */
    private function setupSecret(ServerRequestInterface $request): string
    {
        $session = $this->page->session($request);
        $stored = $session->get(self::SESSION_SETUP_SECRET);
        if (is_string($stored) && ($decoded = base64_decode($stored, true)) !== false) {
            try {
                return $this->encrypter->decrypt($decoded);
            } catch (\Throwable) {
                // Fall through: start a new setup.
            }
        }
        $secret = $this->twoFactor->newSecret();
        $session->set(self::SESSION_SETUP_SECRET, base64_encode($this->encrypter->encrypt($secret)));

        return $secret;
    }

    private function requireSudo(ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->auth->inSudoMode($this->page->session($request))) {
            return null;
        }

        return $this->page->redirect($request, '/sudo?next=' . rawurlencode('/account/2fa'));
    }
}
