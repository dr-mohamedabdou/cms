<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Auth\User\UserStatus;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\PluginRuntime;
use Cms\Notification\NotificationRepository;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Notifications from plugins (capability notifications), the user
 * directory's search() and holds() (users.read), and the content types and
 * outlines a review plan is built from (content.read), ADR-035.
 */
#[CoversNothing]
final class PluginNotifierTest extends ExtensionTestCase
{
    /**
     * @param list<string> $permissions
     */
    private function activate(array $permissions): void
    {
        $this->placePlugin(self::FIXTURES . '/gatekeeper', ['permissions' => $permissions]);
        $this->plugins()->install('gatekeeper');
        $this->plugins()->activate('gatekeeper');
        $this->next();
        $this->app->boot();
    }

    public function testANotificationIsStoredInTheRecipientsLanguageAndEmailed(): void
    {
        $this->activate(['workflow.guard', 'notifications']);
        $reviewer = $this->createUser('reviewer@example.test', ['editor']);
        $this->db->table('users')->where('id', $reviewer->id)->update(['admin_locale' => 'ar']);
        $notifier = $this->service(PluginRuntime::class)->context('gatekeeper')->notifications();

        self::assertTrue($notifier->notify($reviewer->uuid, 'waiting', ['title' => 'الميزانية'], '/admin/content', true, 'warning'));
        $rows = $this->db->table('notifications')->where('user_id', $reviewer->id)->get();
        self::assertCount(1, $rows);
        self::assertSame('plugin.gatekeeper.waiting', $rows[0]['type']);
        self::assertSame('warning', $rows[0]['level']);
        $stored = $this->service(NotificationRepository::class)->page($reviewer->id, 10, 0)[0] ?? null;
        self::assertNotNull($stored);
        self::assertSame('gatekeeper.notification.waiting', $stored->messageKey());

        $mail = $this->mailer()->last();
        self::assertNotNull($mail);
        self::assertSame('reviewer@example.test', $mail->to);
        self::assertSame('«الميزانية» بانتظار مراجعتك.', $mail->subject, 'In the recipient\'s language.');
        self::assertStringContainsString('/admin/content', $mail->text);

        self::assertTrue($notifier->notify($reviewer->uuid, 'waiting', ['title' => 'Quiet']));
        self::assertCount(1, $this->mailer()->sent, 'No e-mail unless asked.');
    }

    public function testInactiveAndUnknownUsersAreNotNotified(): void
    {
        $this->activate(['workflow.guard', 'notifications']);
        $notifier = $this->service(PluginRuntime::class)->context('gatekeeper')->notifications();
        $disabled = $this->createUser('gone@example.test', ['editor'], status: UserStatus::Suspended);
        self::assertFalse($notifier->notify($disabled->uuid, 'waiting', ['title' => 'x'], null, true));
        self::assertFalse($notifier->notify('00000000-0000-4000-8000-000000000000', 'waiting'));
        self::assertFalse($notifier->notify('not-a-uuid', 'waiting'));
        self::assertSame(0, $this->db->table('notifications')->count());
        self::assertSame([], $this->mailer()->sent);
        $this->expectException(\InvalidArgumentException::class);
        $notifier->notify($disabled->uuid, 'Bad Key');
    }

    public function testNotificationsNeedTheirCapability(): void
    {
        $this->activate(['workflow.guard']);
        $this->expectException(CapabilityNotGrantedException::class);
        $this->service(PluginRuntime::class)->context('gatekeeper')->notifications();
    }

    public function testTheDirectorySearchesActiveUsersByNameAndChecksPermissions(): void
    {
        $this->activate(['workflow.guard', 'users.read']);
        $amal = $this->createUser('amal@example.test', ['editor']);
        $this->db->table('users')->where('id', $amal->id)->update(['display_name' => 'Amal Haddad']);
        $omar = $this->createUser('omar@example.test', ['contributor']);
        $this->db->table('users')->where('id', $omar->id)->update(['display_name' => 'Omar Haddad']);
        $gone = $this->createUser('gone@example.test', ['editor'], status: UserStatus::Suspended);
        $this->db->table('users')->where('id', $gone->id)->update(['display_name' => 'Gone Haddad']);
        $admin = $this->createUser('root@example.test', ['super_admin']);
        $users = $this->service(PluginRuntime::class)->context('gatekeeper')->users();

        self::assertSame(['Amal Haddad', 'Omar Haddad'], array_column($users->search('hadd'), 'display_name'), 'Active users only, by name.');
        self::assertSame([], $users->search('amal@example'), 'E-mail addresses are not searched.');
        self::assertCount(1, $users->search('Haddad', 1));
        self::assertSame(['uuid', 'display_name', 'locale'], array_keys($users->search('Amal')[0]));

        self::assertTrue($users->holds($amal->uuid, 'content.post.publish_any'));
        self::assertFalse($users->holds($omar->uuid, 'content.post.publish_any'));
        self::assertFalse($users->holds($gone->uuid, 'content.post.publish_any'), 'A suspended user holds nothing.');
        self::assertTrue($users->holds($admin->uuid, 'anything.at.all'), 'A super administrator holds every permission.');
        self::assertFalse($users->holds('nope', 'content.view'));
    }

    public function testContentTypesAndAnOutlineInTreeOrder(): void
    {
        $this->activate(['workflow.guard', 'content.read']);
        $content = $this->service(PluginRuntime::class)->context('gatekeeper')->content();
        $types = [];
        foreach ($content->types() as $type) {
            $types[$type['key']] = [$type['hierarchical'], $type['review']];
        }
        self::assertSame([true, true], $types['page'] ?? null, 'Pages are hierarchical and reviewed.');
        self::assertSame([false, true], $types['post'] ?? null);
        self::assertSame([false, false], $types['reusable_block'] ?? null, 'The direct workflow has no review step.');

        $about = $this->content()->create('page', 'en', ['title' => 'About']);
        $services = $this->content()->create('page', 'en', ['title' => 'Services']);
        $permits = $this->content()->create('page', 'en', ['title' => 'Permits', 'parent' => $services->uuid]);
        $this->content()->create('page', 'en', ['title' => 'Building', 'parent' => $permits->uuid]);
        $this->content()->create('page', 'en', ['title' => 'Archive', 'parent' => $services->uuid]);
        $this->content()->create('page', 'ar', ['title' => 'من نحن']);
        $outline = array_map(static fn(array $row): string => str_repeat('-', $row['depth']) . $row['title'], $content->outline('page', 'en'));
        self::assertSame(['About', 'Services', '-Archive', '-Permits', '--Building'], $outline);
        self::assertSame($about->translationGroup, $content->outline('page', 'en')[0]['group']);
        self::assertSame(['من نحن'], array_column($content->outline('page', 'ar'), 'title'), 'One language at a time.');
        self::assertSame([], $content->outline('nothing', 'en'));
        self::assertCount(2, $content->outline('page', 'en', 2), 'The limit holds.');
    }
}
