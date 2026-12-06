<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\InvitationService;
use Cms\Contracts\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Accepting an invitation: the invitee chooses a password.
 */
final readonly class InvitationController
{
    public function __construct(private AuthPage $page, private InvitationService $invitations) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $token = self::token($request);
        $user = $this->invitations->pendingUser($token);
        if ($user === null) {
            return $this->page->render($request, 'auth/invite.html.twig', ['invalid' => true], 410);
        }

        return $this->page->render($request, 'auth/invite.html.twig', ['token' => $token, 'invitee' => ['email' => $user->email, 'name' => $user->displayName]]);
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $token = self::token($request);
        $user = $this->invitations->pendingUser($token);
        if ($user === null) {
            return $this->page->render($request, 'auth/invite.html.twig', ['invalid' => true], 410);
        }
        $invitee = ['email' => $user->email, 'name' => $user->displayName];
        $password = $this->page->input($request, 'password');
        if (!hash_equals($password, $this->page->input($request, 'password_confirmation'))) {
            return $this->page->render($request, 'auth/invite.html.twig', ['token' => $token, 'invitee' => $invitee, 'errors' => ['password_confirmation' => 'password.error.mismatch']], 422);
        }
        try {
            $this->invitations->accept($token, $password);
        } catch (ValidationException $e) {
            return $this->page->render($request, 'auth/invite.html.twig', ['token' => $token, 'invitee' => $invitee, 'errors' => $e->errors], 422);
        }

        return $this->page->redirect($request, '/login?notice=invite_accepted');
    }

    private static function token(ServerRequestInterface $request): string
    {
        $token = $request->getAttribute('token');

        return is_string($token) ? $token : '';
    }
}
