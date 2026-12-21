<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Admin\Http\Content\OwnershipController;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Auth\User\UserStatus;
use Cms\Console\ConsoleKernel;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\OwnershipService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Ownership transfer (`content.transfer`, ADR-035).
 */
#[CoversClass(OwnershipService::class)]
#[CoversClass(OwnershipController::class)]
final class OwnershipTest extends ContentTestCase
{
    public function testAnAdministratorGivesOneItemToAnotherUser(): void
    {
        $author = $this->createUser('author@example.test', [SystemRoles::AUTHOR]);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($author);
        $post = $this->content()->create('post', 'en', ['title' => 'Field notes']);

        $this->actAs($editor);
        try {
            $this->service(OwnershipService::class)->transferItem($post->uuid, $editor->uuid);
            self::fail('An editor transferred ownership.');
        } catch (AuthorizationException) {
        }

        $this->actAs($admin);
        $moved = $this->service(OwnershipService::class)->transferItem($post->uuid, $editor->uuid);
        self::assertSame($editor->id, $moved->ownerId);
        self::assertSame(['owner' => 'validation.content.same_owner'], $this->errors(fn() => $this->service(OwnershipService::class)->transferItem($post->uuid, $editor->uuid)));
        $suspended = $this->createUser('gone@example.test', [SystemRoles::EDITOR], status: UserStatus::Suspended);
        self::assertSame(['owner' => 'validation.content.owner'], $this->errors(fn() => $this->service(OwnershipService::class)->transferItem($post->uuid, $suspended->uuid)));
        self::assertSame(['owner' => 'validation.content.owner'], $this->errors(fn() => $this->service(OwnershipService::class)->transferItem($post->uuid, 'nobody')));

        $audit = $this->db->table('audit_log')->where('action', 'content.ownership_transferred')->get();
        self::assertCount(1, $audit);
        $notifications = $this->db->table('notifications')->where('user_id', $editor->id)->get();
        self::assertSame(['content.ownership_received'], array_column($notifications, 'type'));
    }

    public function testEveryItemOfAUserMovesOptionallyByType(): void
    {
        $leaving = $this->createUser('leaving@example.test', [SystemRoles::EDITOR]);
        $staying = $this->createUser('staying@example.test', [SystemRoles::EDITOR]);
        $this->actAs($leaving);
        $this->content()->create('post', 'en', ['title' => 'One']);
        $this->content()->create('post', 'ar', ['title' => 'اثنان']);
        $page = $this->content()->create('page', 'en', ['title' => 'Three']);
        $this->actAs(null);
        $ownership = $this->service(OwnershipService::class);
        self::assertSame(['page' => 1, 'post' => 2], $ownership->ownedCounts($leaving));

        self::assertSame(2, $ownership->transferAll($leaving->uuid, $staying->uuid, 'post'));
        self::assertSame(['page' => 1], $ownership->ownedCounts($leaving));
        self::assertSame(['type' => 'validation.invalid'], $this->errors(fn() => $ownership->transferAll($leaving->uuid, $staying->uuid, 'nothing')));
        self::assertSame(1, $ownership->transferAll($leaving->uuid, $staying->uuid));
        self::assertSame([], $ownership->ownedCounts($leaving));
        self::assertSame($staying->id, $this->service(ContentItemRepository::class)->findByUuid($page->uuid)?->ownerId);
        self::assertSame(0, $ownership->transferAll($leaving->uuid, $staying->uuid), 'Nothing left to move.');
        self::assertSame(3, $this->db->table('audit_log')->where('action', 'content.ownership_transferred')->count());
        self::assertSame(2, $this->db->table('notifications')->where('user_id', $staying->id)->count(), 'No notification for an empty transfer.');
    }

    public function testTheConsoleCommandMovesContent(): void
    {
        $leaving = $this->createUser('leaving@example.test', [SystemRoles::EDITOR]);
        $staying = $this->createUser('staying@example.test', [SystemRoles::EDITOR]);
        $this->actAs($leaving);
        $this->content()->create('post', 'en', ['title' => 'One']);
        $this->actAs(null);
        $console = $this->service(ConsoleKernel::class)->console();
        $console->setAutoExit(false);
        $output = new BufferedOutput();
        self::assertSame(0, $console->run(new ArrayInput(['command' => 'content:transfer', 'from' => 'leaving@example.test', 'to' => $staying->uuid]), $output));
        self::assertStringContainsString('1 item(s) moved from leaving@example.test to staying@example.test.', $output->fetch());
        self::assertSame(2, $console->run(new ArrayInput(['command' => 'content:transfer', 'from' => 'leaving@example.test', 'to' => 'nobody@example.test']), $output));
    }

    public function testTheAdministrationScreens(): void
    {
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $leaving = $this->createUser('leaving@example.test', [SystemRoles::EDITOR]);
        $this->db->table('users')->where('id', $leaving->id)->update(['display_name' => 'Leaving Person']);
        $staying = $this->createUser('staying@example.test', [SystemRoles::EDITOR]);
        $this->db->table('users')->where('id', $staying->id)->update(['display_name' => 'Staying Person']);
        $this->actAs($leaving);
        $post = $this->content()->create('post', 'en', ['title' => 'Field notes']);
        $this->content()->create('page', 'en', ['title' => 'About']);
        $this->actAs(null);

        $client = $this->client();
        $this->session($client, $admin, true);
        $user = (string) $client->get('/admin/users/' . $leaving->uuid)->getBody();
        self::assertStringContainsString('/admin/users/' . $leaving->uuid . '/content', $user);
        $page = $client->get('/admin/users/' . $leaving->uuid . '/content');
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getBody();
        self::assertStringContainsString('2 items', $html);
        self::assertStringContainsString('Staying Person', $html);
        self::assertStringNotContainsString('<option value="' . $leaving->uuid . '"', $html, 'The current owner is not offered.');

        $refused = $client->post('/admin/users/' . $leaving->uuid . '/content', ['owner' => '', 'type' => '']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('Choose an active user as the new owner.', (string) $refused->getBody());

        $this->session($client, $admin, false);
        self::assertStringContainsString('/sudo', $client->post('/admin/users/' . $leaving->uuid . '/content', ['owner' => $staying->uuid, 'type' => 'post'])->getHeaderLine('Location'));
        $this->session($client, $admin, true);
        self::assertSame(303, $client->post('/admin/users/' . $leaving->uuid . '/content', ['owner' => $staying->uuid, 'type' => 'post'])->getStatusCode());
        self::assertStringContainsString('1 item was transferred.', (string) $client->get('/admin/users/' . $leaving->uuid . '/content')->getBody());

        // One item from its edit screen.
        $editor = (string) $client->get('/admin/content/post/' . $post->uuid)->getBody();
        self::assertStringContainsString('Owned by Staying Person.', $editor);
        self::assertSame(303, $client->post('/admin/content/post/' . $post->uuid . '/owner', ['owner' => $leaving->uuid])->getStatusCode());
        self::assertStringContainsString('Leaving Person now owns this item.', (string) $client->get('/admin/content/post/' . $post->uuid)->getBody());

        // An editor sees no owner form and is refused.
        $other = $this->client();
        $this->session($other, $staying, true);
        self::assertStringNotContainsString('/owner"', (string) $other->get('/admin/content/post/' . $post->uuid)->getBody());
        self::assertSame(403, $other->post('/admin/content/post/' . $post->uuid . '/owner', ['owner' => $staying->uuid])->getStatusCode());
        self::assertSame(403, $other->get('/admin/users/' . $leaving->uuid . '/content')->getStatusCode());
    }

    /**
     * @return array<string, string>
     */
    private function errors(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors;
        }
        self::fail('No validation error.');
    }

    private function session(TestClient $client, User $user, bool $sudo): void
    {
        $now = $this->clock()->now()->getTimestamp();
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $now,
            AuthenticationService::SESSION_SUDO_AT => $sudo ? $now : $now - 86400,
        ]);
    }
}
