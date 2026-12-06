<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Notification\NotificationRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The signed-in user's notifications. Every query is limited to that user.
 */
final readonly class NotificationController
{
    public function __construct(private AdminPage $page, private NotificationRepository $notifications) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->page->user($request);
        $pagination = $this->page->pagination($request, $this->notifications->count($user->id));

        return $this->page->render($request, 'admin/notifications.html.twig', [
            'page_title' => 'notifications.title',
            'notifications' => $this->notifications->page($user->id, $pagination['limit'], $pagination['offset']),
            'pagination' => $pagination,
        ]);
    }

    public function markRead(ServerRequestInterface $request): ResponseInterface
    {
        $this->notifications->markRead($this->page->user($request)->id, $this->page->parameter($request, 'uuid'));

        return $this->page->redirect($request, '/account/notifications');
    }

    public function markAllRead(ServerRequestInterface $request): ResponseInterface
    {
        $count = $this->notifications->markAllRead($this->page->user($request)->id);
        $this->page->flash($request, 'success', 'notifications.all_read', ['count' => $count]);

        return $this->page->redirect($request, '/account/notifications');
    }
}
