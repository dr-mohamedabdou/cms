<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\PasswordResetService;
use Cms\Contracts\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Forgotten-password request and reset pages.
 */
final readonly class PasswordController
{
    public function __construct(private AuthPage $page, private PasswordResetService $resets) {}

    public function showForgot(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'auth/forgot.html.twig');
    }

    public function submitForgot(ServerRequestInterface $request): ResponseInterface
    {
        $email = trim($this->page->input($request, 'email'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->page->render($request, 'auth/forgot.html.twig', ['values' => ['email' => $email], 'errors' => ['email' => 'validation.email']], 422);
        }
        $this->resets->request($email);

        // The same answer whether or not the account exists.
        return $this->page->render($request, 'auth/forgot.html.twig', ['sent' => true]);
    }

    public function showReset(ServerRequestInterface $request): ResponseInterface
    {
        $token = self::token($request);
        if (!$this->resets->isValid($token)) {
            return $this->page->render($request, 'auth/reset.html.twig', ['invalid' => true], 410);
        }

        return $this->page->render($request, 'auth/reset.html.twig', ['token' => $token]);
    }

    public function submitReset(ServerRequestInterface $request): ResponseInterface
    {
        $token = self::token($request);
        $password = $this->page->input($request, 'password');
        if (!hash_equals($password, $this->page->input($request, 'password_confirmation'))) {
            return $this->page->render($request, 'auth/reset.html.twig', ['token' => $token, 'errors' => ['password_confirmation' => 'password.error.mismatch']], 422);
        }
        try {
            $this->resets->reset($token, $password);
        } catch (ValidationException $e) {
            if (isset($e->errors['token'])) {
                return $this->page->render($request, 'auth/reset.html.twig', ['invalid' => true], 410);
            }

            return $this->page->render($request, 'auth/reset.html.twig', ['token' => $token, 'errors' => $e->errors], 422);
        }

        return $this->page->redirect($request, '/login?notice=password_reset');
    }

    private static function token(ServerRequestInterface $request): string
    {
        $token = $request->getAttribute('token');

        return is_string($token) ? $token : '';
    }
}
