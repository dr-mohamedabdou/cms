<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\User\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Minimal administration landing page until the Phase 5 admin shell.
 */
final readonly class AdminController
{
    public function __construct(private AuthPage $page, private UserRepository $users) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->page->user($request);

        return $this->page->render($request, 'admin/home.html.twig', [
            'roles' => $this->users->roleSlugs($user->id),
            'two_factor' => $user->hasTwoFactor(),
        ]);
    }
}
