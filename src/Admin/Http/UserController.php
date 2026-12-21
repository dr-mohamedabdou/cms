<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Auth\InvitationService;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\Role;
use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserService;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * User administration (ADR-024). Users are added by invitation only. Role
 * changes, suspension and two-factor resets need a recent password (sudo).
 * The services enforce permissions and the user policy; this controller only
 * translates their results into pages.
 */
final readonly class UserController
{
    public function __construct(
        private AdminPage $page,
        private UserRepository $users,
        private UserService $userService,
        private InvitationService $invitations,
        private RoleRepository $roles,
        private AuthorizerInterface $authorizer,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $term = $this->page->query($request, 'q');
        $status = UserStatus::tryFrom($this->page->query($request, 'status'));
        $roleSlug = $this->page->query($request, 'role');
        $roles = $this->roles->all();
        $role = in_array($roleSlug, array_map(static fn(Role $r): string => $r->slug, $roles), true) ? $roleSlug : null;

        $total = $this->users->search($term, $status, $role, 1, 0)['total'];
        $pagination = $this->page->pagination($request, $total, ['q' => $term, 'status' => $status->value ?? '', 'role' => $role ?? '']);
        $result = $this->users->search($term, $status, $role, $pagination['limit'], $pagination['offset']);

        return $this->page->render($request, 'admin/users/index.html.twig', [
            'page_title' => 'users.title',
            'users' => $result['users'],
            'user_roles' => $this->users->roleSlugsFor(array_map(static fn(User $u): int => $u->id, $result['users'])),
            'role_labels' => $this->roleLabels($request, $roles),
            'filters' => ['q' => $term, 'status' => $status->value ?? '', 'role' => $role ?? ''],
            'statuses' => array_map(static fn(UserStatus $s): string => $s->value, UserStatus::cases()),
            'pagination' => $pagination,
            'now' => $this->clock->now(),
            'can_invite' => $this->authorizer->isAllowed(CorePermissions::USERS_MANAGE),
        ]);
    }

    public function showInvite(ServerRequestInterface $request): ResponseInterface
    {
        return $this->inviteForm($request, ['admin_locale' => $this->page->locale($request), 'roles' => []]);
    }

    public function invite(ServerRequestInterface $request): ResponseInterface
    {
        $values = [
            'email' => $this->page->input($request, 'email'),
            'display_name' => $this->page->input($request, 'display_name'),
            'admin_locale' => $this->page->input($request, 'admin_locale'),
            'roles' => $this->page->inputList($request, 'roles'),
        ];
        if ($values['roles'] !== [] && ($redirect = $this->page->requireSudo($request, '/admin/users/invite')) !== null) {
            return $redirect;
        }
        try {
            $result = $this->invitations->invite($values['email'], $values['display_name'], $values['roles'], $values['admin_locale']);
        } catch (ValidationException $e) {
            $errors = $e->errors;
            if (isset($errors['locale'])) {
                $errors['admin_locale'] = $errors['locale'];
                unset($errors['locale']);
            }

            return $this->inviteForm($request, $values, $errors, 422);
        }
        $this->page->flash($request, $result['sent'] ? 'success' : 'warning', $result['sent'] ? 'users.invited' : 'users.invited_mail_failed', ['email' => $result['user']->email]);

        return $this->page->redirect($request, '/admin/users/' . $result['user']->uuid);
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);

        return $this->detail($request, $user, ['display_name' => $user->displayName, 'admin_locale' => $user->adminLocale]);
    }

    public function updateProfile(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        $values = ['display_name' => $this->page->input($request, 'display_name'), 'admin_locale' => $this->page->input($request, 'admin_locale')];
        try {
            $this->userService->updateProfile($user->uuid, $values['display_name'], $values['admin_locale']);
        } catch (ValidationException $e) {
            return $this->detail($request, $user, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'users.saved');

        return $this->page->redirect($request, '/admin/users/' . $user->uuid);
    }

    public function updateRoles(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        if (($redirect = $this->page->requireSudo($request, '/admin/users/' . $user->uuid)) !== null) {
            return $redirect;
        }

        return $this->act($request, $user, fn() => $this->userService->setRoles($user->uuid, $this->page->inputList($request, 'roles')), 'users.roles_saved');
    }

    public function suspend(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        if (($redirect = $this->page->requireSudo($request, '/admin/users/' . $user->uuid)) !== null) {
            return $redirect;
        }

        return $this->act($request, $user, fn() => $this->userService->suspend($user->uuid), 'users.suspended');
    }

    public function activate(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);

        return $this->act($request, $user, fn() => $this->userService->activate($user->uuid), 'users.activated');
    }

    public function unlock(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);

        return $this->act($request, $user, fn() => $this->userService->unlock($user->uuid), 'users.unlocked');
    }

    public function resetTwoFactor(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        if (($redirect = $this->page->requireSudo($request, '/admin/users/' . $user->uuid)) !== null) {
            return $redirect;
        }

        return $this->act($request, $user, fn() => $this->userService->resetTwoFactor($user->uuid), 'users.two_factor_reset');
    }

    public function resendInvitation(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        try {
            $sent = $this->invitations->resend($user->uuid)['sent'];
        } catch (ValidationException $e) {
            return $this->detail($request, $user, ['display_name' => $user->displayName, 'admin_locale' => $user->adminLocale], $e->errors, 422);
        }
        $this->page->flash($request, $sent ? 'success' : 'warning', $sent ? 'users.invitation_resent' : 'users.invited_mail_failed', ['email' => $user->email]);

        return $this->page->redirect($request, '/admin/users/' . $user->uuid);
    }

    /**
     * Runs a service call; on a validation error shows the user page with it.
     *
     * @param \Closure(): mixed $action
     */
    private function act(ServerRequestInterface $request, User $user, \Closure $action, string $successKey): ResponseInterface
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $this->detail($request, $user, ['display_name' => $user->displayName, 'admin_locale' => $user->adminLocale], $e->errors, 422);
        }
        $this->page->flash($request, 'success', $successKey, ['name' => $user->displayName]);

        return $this->page->redirect($request, '/admin/users/' . $user->uuid);
    }

    private function target(ServerRequestInterface $request): User
    {
        return $this->users->findByUuid($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function detail(ServerRequestInterface $request, User $user, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $roles = $this->roles->all();
        $self = $this->page->user($request)->uuid === $user->uuid;

        return $this->page->render($request, 'admin/users/show.html.twig', [
            'page_title' => 'users.detail',
            'breadcrumbs' => [['label' => $this->translator->translate('users.title', [], $this->page->locale($request)), 'path' => '/admin/users'], ['label' => $user->displayName, 'path' => '']],
            'target' => $user,
            'target_roles' => $this->users->roleSlugs($user->id),
            'role_options' => $this->roleOptions($request, $roles),
            'values' => $values,
            'errors' => $errors,
            'language_options' => $this->languageOptions(),
            'is_self' => $self,
            'locked' => $user->isLocked($this->clock->now()),
            'can_manage' => !$self && $this->authorizer->isAllowed(CorePermissions::USERS_MANAGE),
            'can_manage_roles' => !$self && $this->authorizer->isAllowed(CorePermissions::USERS_MANAGE_ROLES),
            'can_transfer' => $this->authorizer->isAllowed(\Cms\Content\ContentPermissions::TRANSFER),
        ], $status);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function inviteForm(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        return $this->page->render($request, 'admin/users/invite.html.twig', [
            'page_title' => 'users.invite',
            'breadcrumbs' => [['label' => $this->translator->translate('users.title', [], $this->page->locale($request)), 'path' => '/admin/users'], ['label' => $this->translator->translate('users.invite', [], $this->page->locale($request)), 'path' => '']],
            'values' => $values,
            'errors' => $errors,
            'language_options' => $this->languageOptions(),
            'role_options' => $this->roleOptions($request, $this->roles->all()),
            'can_manage_roles' => $this->authorizer->isAllowed(CorePermissions::USERS_MANAGE_ROLES),
        ], $status);
    }

    /**
     * @param list<Role> $roles
     *
     * @return list<array{value: string, label: string, hint: string}>
     */
    private function roleOptions(ServerRequestInterface $request, array $roles): array
    {
        $locale = $this->page->locale($request);

        return array_map(static fn(Role $role): array => ['value' => $role->slug, 'label' => $role->label($locale), 'hint' => $role->describe($locale)], $roles);
    }

    /**
     * @param list<Role> $roles
     *
     * @return array<string, string>
     */
    private function roleLabels(ServerRequestInterface $request, array $roles): array
    {
        $labels = [];
        foreach ($roles as $role) {
            $labels[$role->slug] = $role->label($this->page->locale($request));
        }

        return $labels;
    }

    /**
     * @return list<array{value: string, label: string, lang: string}>
     */
    private function languageOptions(): array
    {
        return array_map(fn(string $code): array => ['value' => $code, 'label' => $this->translator->translate('language.native.' . $code, [], $code), 'lang' => $code], UserService::LOCALES);
    }
}
