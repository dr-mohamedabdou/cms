<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Auth\Rbac\Role;
use Cms\Auth\Rbac\RoleRepository;
use Cms\Auth\Rbac\RoleService;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Role administration (ADR-024). Every change needs a recent password (sudo).
 */
final readonly class RoleController
{
    public function __construct(
        private AdminPage $page,
        private RoleRepository $roles,
        private RoleService $service,
        private AuthorizerInterface $authorizer,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/roles/index.html.twig', [
            'page_title' => 'roles.title',
            'roles' => $this->roles->all(),
            'permission_count' => count($this->roles->permissions()),
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, ['slug' => '', 'name' => [], 'description' => [], 'requires_2fa' => false, 'permissions' => []]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, '/admin/roles/new')) !== null) {
            return $redirect;
        }
        $values = $this->values($request);
        try {
            $role = $this->service->create($values['slug'], $values['name'], $values['description'], $values['requires_2fa'], $values['permissions']);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'roles.created', ['name' => $role->label($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/roles/' . $role->slug);
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $role = $this->target($request);

        return $this->form($request, $role, ['slug' => $role->slug, 'name' => $role->name, 'description' => $role->description, 'requires_2fa' => $role->requiresTwoFactor, 'permissions' => $role->permissions]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $role = $this->target($request);
        if (($redirect = $this->page->requireSudo($request, '/admin/roles/' . $role->slug)) !== null) {
            return $redirect;
        }
        $values = ['slug' => $role->slug] + $this->values($request);
        // Permissions the editor does not hold are shown disabled, and browsers
        // do not submit disabled fields: keep them as they are.
        $kept = array_filter($role->permissions, fn(string $p): bool => !$this->authorizer->isAllowed($p));
        $values['permissions'] = array_values(array_unique([...$values['permissions'], ...$kept]));
        try {
            $this->service->update($role->slug, $values['name'], $values['description'], $values['requires_2fa'], $values['permissions']);
        } catch (ValidationException $e) {
            return $this->form($request, $role, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'roles.saved', ['name' => $role->label($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/roles/' . $role->slug);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $role = $this->target($request);
        if (($redirect = $this->page->requireSudo($request, '/admin/roles/' . $role->slug)) !== null) {
            return $redirect;
        }
        try {
            $this->service->delete($role->slug);
        } catch (ValidationException $e) {
            return $this->form($request, $role, ['slug' => $role->slug, 'name' => $role->name, 'description' => $role->description, 'requires_2fa' => $role->requiresTwoFactor, 'permissions' => $role->permissions], $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'roles.deleted', ['name' => $role->label($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/roles');
    }

    /**
     * @return array{slug: string, name: array<string, string>, description: array<string, string>, requires_2fa: bool, permissions: list<string>}
     */
    private function values(ServerRequestInterface $request): array
    {
        return [
            'slug' => strtolower(trim($this->page->input($request, 'slug'))),
            'name' => $this->page->inputMap($request, 'name'),
            'description' => $this->page->inputMap($request, 'description'),
            'requires_2fa' => $this->page->input($request, 'requires_2fa') === '1',
            'permissions' => $this->page->inputList($request, 'permissions'),
        ];
    }

    private function target(ServerRequestInterface $request): Role
    {
        return $this->roles->find($this->page->parameter($request, 'slug')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array{slug: string, name: array<string, string>, description: array<string, string>, requires_2fa: bool, permissions: list<string>} $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?Role $role, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $permissions = [];
        foreach ($this->roles->permissions() as $permission) {
            $group = explode('.', $permission['key'])[0];
            $permissions[$group][] = [
                'value' => $permission['key'],
                'label' => Role::pick($permission['description'], $locale) ?? $permission['key'],
                'code' => $permission['key'],
                'hint' => $permission['dangerous'] ? $this->translator->translate('roles.dangerous', [], $locale) : null,
                'warning' => $permission['dangerous'],
                // Permissions the current user does not hold cannot be granted or revoked by them.
                'disabled' => !$this->authorizer->isAllowed($permission['key']),
            ];
        }
        ksort($permissions);
        $title = $role === null ? $this->translator->translate('roles.new', [], $locale) : $role->label($locale);

        return $this->page->render($request, 'admin/roles/form.html.twig', [
            'page_title' => $role === null ? 'roles.new' : 'roles.edit',
            'breadcrumbs' => [['label' => $this->translator->translate('roles.title', [], $locale), 'path' => '/admin/roles'], ['label' => $title, 'path' => '']],
            'role' => $role,
            'heading' => $title,
            'values' => $values,
            'errors' => $errors,
            'permission_groups' => $permissions,
            'text_languages' => $this->translator->available(),
        ], $status);
    }
}
