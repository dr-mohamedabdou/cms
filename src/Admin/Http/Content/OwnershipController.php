<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Http\AdminPage;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Content\OwnershipService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Ownership transfer (`content.transfer`, ADR-035): a user's content on
 * Users → (user) → Content, moved to another user behind sudo, and one
 * item's owner from its edit screen.
 */
final readonly class OwnershipController
{
    public function __construct(
        private AdminPage $page,
        private OwnershipService $ownership,
        private UserRepository $users,
        private ContentTypeRepository $types,
        private TranslatorInterface $translator,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, $this->target($request), ['owner' => '', 'type' => '']);
    }

    public function transfer(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->target($request);
        $path = '/admin/users/' . $user->uuid . '/content';
        if (($redirect = $this->page->requireSudo($request, $path)) !== null) {
            return $redirect;
        }
        $values = ['owner' => $this->page->input($request, 'owner'), 'type' => $this->page->input($request, 'type')];
        try {
            $count = $this->ownership->transferAll($user->uuid, $values['owner'], $values['type'] === '' ? null : $values['type']);
        } catch (ValidationException $e) {
            return $this->form($request, $user, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'content.ownership.transferred', ['count' => $count]);

        return $this->page->redirect($request, $path);
    }

    public function item(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->page->parameter($request, 'type');
        $uuid = $this->page->parameter($request, 'uuid');
        try {
            $item = $this->ownership->transferItem($uuid, $this->page->input($request, 'owner'));
            $this->page->flash($request, 'success', 'content.ownership.item_transferred', ['name' => $item->ownerName ?? '']);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }
        } catch (AuthorizationException) {
            $this->page->flash($request, 'danger', 'content.transition.denied');
        }

        return $this->page->redirect($request, '/admin/content/' . $type . '/' . $uuid);
    }

    /**
     * @param array{owner: string, type: string} $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, User $user, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $counts = $this->ownership->ownedCounts($user);
        $rows = [];
        $typeOptions = [['value' => '', 'label' => $this->translator->translate('content.ownership.all_types', [], $locale)]];
        foreach ($counts as $key => $count) {
            $label = $this->types->find($key)?->name($locale) ?? $key;
            $rows[] = ['label' => $label, 'count' => $count];
            $typeOptions[] = ['value' => $key, 'label' => $label];
        }
        $owners = [['value' => '', 'label' => $this->translator->translate('content.ownership.choose', [], $locale)]];
        foreach ($this->ownership->candidates() as $candidate) {
            if ($candidate->id !== $user->id) {
                $owners[] = ['value' => $candidate->uuid, 'label' => $candidate->displayName];
            }
        }

        return $this->page->render($request, 'admin/content/ownership.html.twig', [
            'page_title' => 'content.ownership.title',
            'breadcrumbs' => [
                ['label' => $this->translator->translate('users.title', [], $locale), 'path' => '/admin/users'],
                ['label' => $user->displayName, 'path' => '/admin/users/' . $user->uuid],
                ['label' => $this->translator->translate('content.ownership.title', [], $locale), 'path' => ''],
            ],
            'target' => $user,
            'counts' => $rows,
            'total' => array_sum($counts),
            'owner_options' => $owners,
            'type_options' => $typeOptions,
            'values' => $values,
            'errors' => $errors,
        ], $status);
    }

    private function target(ServerRequestInterface $request): User
    {
        return $this->users->findByUuid($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
    }
}
