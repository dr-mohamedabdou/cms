<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Workflows;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\Registration;
use Cms\I18n\LanguageRepository;
use Cms\Report\ReportService;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\TestClient;
use CmsWorkflows\ReviewTimesReport;
use CmsWorkflows\Store;
use PHPUnit\Framework\Attributes\CoversNothing;
use Psr\Http\Message\ResponseInterface;

/**
 * The approval workflows module (ADR-035) end to end: review plans, a
 * multi-level review with its refusals, edits and rejections during review,
 * the bypass permission, sections and languages, reminders and escalation,
 * the queue, and what deactivating the module does.
 */
#[CoversNothing]
final class WorkflowsModuleTest extends ExtensionTestCase
{
    private User $first;
    private User $second;
    private User $third;
    private User $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/workflows');
        $this->plugins()->install('workflows');
        $this->plugins()->activate('workflows');
        $this->next();
        $this->app->boot();
        $this->first = $this->createUser('first@example.com', [SystemRoles::EDITOR]);
        $this->second = $this->createUser('second@example.com', [SystemRoles::EDITOR]);
        $this->third = $this->createUser('third@example.com', [SystemRoles::EDITOR]);
        $this->writer = $this->createUser('writer@example.com', [SystemRoles::CONTRIBUTOR]);
    }

    public function testAnItemPassesEveryLevelBeforeItIsPublished(): void
    {
        $this->plan('post', [[[$this->first]], [[$this->second, $this->third], 2]]);
        $item = $this->submitted('Budget 2027');
        self::assertSame('“Budget 2027” is waiting for your review (level 1 of 2)', $this->lastSubject());
        self::assertSame(['first@example.com'], $this->mailedTo(), 'The first level is told by e-mail.');
        self::assertSame(1, $this->notifications($this->first, 'plugin.workflows.waiting'));

        $this->actAs($this->first);
        $held = $this->workflow()->step($item->uuid, 'approve');
        self::assertNotNull($held->held, 'Approving the first of two levels holds the item.');
        self::assertSame(ContentStatus::IN_REVIEW, $held->item->status);
        self::assertSame(['second@example.com', 'third@example.com'], $this->mailedTo(), 'The second level is told next.');
        self::assertSame(['transition' => 'workflows.refused.not_reviewer'], $this->errors(fn() => $this->workflow()->apply($item->uuid, 'approve')), 'The first level is done.');

        $this->actAs($this->second);
        self::assertSame(ContentStatus::IN_REVIEW, $this->workflow()->apply($item->uuid, 'approve')->status, 'One of two required approvals.');
        self::assertSame(['transition' => 'workflows.refused.already'], $this->errors(fn() => $this->workflow()->apply($item->uuid, 'approve')));

        $this->actAs($this->third);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($item->uuid, 'approve')->status);
        self::assertSame('approved', $this->round($item)['status']);
        self::assertSame(3, $this->db->table('p_workflows_approvals')->count());

        $history = $this->workflow()->history($this->reload($item));
        self::assertCount(4, $history, 'Submit, two held approvals and the last approval.');
        self::assertSame(['level' => 2, 'levels' => 2], $history[1]['held']['parameters'] ?? null, 'Newest first.');
        self::assertSame(['level' => 1, 'levels' => 2], $history[2]['held']['parameters'] ?? null);
        self::assertSame(2, $this->db->table('audit_log')->where('action', 'content.transition_held')->count());
    }

    public function testOwnersAndRepeatApproversAreRefusedUnlessThePlanAllowsIt(): void
    {
        $this->plan('post', [[[$this->first, $this->second]], [[$this->first, $this->third]]]);
        $this->actAs($this->first);
        $own = $this->content()->create('post', 'en', ['title' => 'Own news']);
        $this->workflow()->apply($own->uuid, 'submit');
        self::assertSame(['transition' => 'workflows.refused.owner'], $this->errors(fn() => $this->workflow()->apply($own->uuid, 'approve')));
        self::assertArrayNotHasKey('approve', $this->workflow()->available($this->reload($own)), 'A refused step is not offered.');

        $item = $this->submitted('Notice');
        $this->actAs($this->first);
        $this->workflow()->apply($item->uuid, 'approve');
        self::assertSame(['transition' => 'workflows.refused.repeat'], $this->errors(fn() => $this->workflow()->apply($item->uuid, 'approve')));
        $this->actAs($this->third);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($item->uuid, 'approve')->status);

        $this->db->table('p_workflows_plans')->where('id', '>', 0)->update(['allow_owner' => true, 'allow_repeat' => true]);
        $this->actAs($this->first);
        $mine = $this->content()->create('post', 'en', ['title' => 'Mine again']);
        $this->workflow()->apply($mine->uuid, 'submit');
        $this->workflow()->apply($mine->uuid, 'approve');
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($mine->uuid, 'approve')->status, 'The plan allows both.');
    }

    public function testAnEditDuringReviewStartsTheReviewAgain(): void
    {
        $this->plan('post', [[[$this->first]], [[$this->second]]]);
        $item = $this->submitted('Timetable');
        $this->actAs($this->first);
        $this->workflow()->apply($item->uuid, 'approve');
        self::assertSame(1, $this->round($item)['level']);

        $this->mailer()->sent = [];
        $this->actAs($this->first);
        $this->content()->save($item->uuid, ['title' => 'Timetable', 'revision' => $this->reload($item)->revisionCount]);
        self::assertSame(1, $this->round($item)['level'], 'Regression: a save that changes nothing (the editor\'s "Save and approve") keeps the approvals.');
        self::assertSame([], $this->mailedTo());

        $this->content()->save($item->uuid, ['title' => 'Timetable (corrected)', 'revision' => $this->reload($item)->revisionCount]);
        self::assertSame(0, $this->round($item)['level'], 'Back to the first level.');
        self::assertStringContainsString('was changed during review', $this->lastSubject());
        self::assertSame(['first@example.com'], $this->mailedTo());
        self::assertSame(1, $this->notifications($this->first, 'plugin.workflows.changed'));

        $this->actAs($this->second);
        self::assertSame(['transition' => 'workflows.refused.not_reviewer'], $this->errors(fn() => $this->workflow()->apply($item->uuid, 'approve')), 'The old approval no longer counts.');
        $this->actAs($this->first);
        $this->workflow()->apply($item->uuid, 'approve');
        $this->actAs($this->second);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($item->uuid, 'approve')->status);
    }

    public function testTheReviewTimesReport(): void
    {
        $this->plan('post', [[[$this->first], 1, 24], [[$this->second]]]);
        $published = $this->submitted('Published');
        $rejected = $this->submitted('Rejected');
        $waiting = $this->submitted('Waiting');
        $edited = $this->submitted('Edited');
        $this->clock()->advance('+1 hour');
        $this->actAs($this->writer);
        $this->content()->save($edited->uuid, ['title' => 'Edited again', 'revision' => $this->reload($edited)->revisionCount]);
        $this->clock()->advance('+1 hour');
        $this->actAs($this->first);
        $this->workflow()->apply($published->uuid, 'approve');
        $this->clock()->advance('+3 hours');
        $this->actAs($this->second);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($published->uuid, 'approve')->status);
        $this->clock()->advance('+5 hours');
        $this->actAs($this->first);
        $this->workflow()->apply($rejected->uuid, 'approve');
        $this->clock()->advance('+1 hour');
        $this->actAs($this->second);
        $this->workflow()->apply($rejected->uuid, 'reject', 'Not yet.');
        $this->clock()->advance('+14 hours');
        self::assertSame('2 reminder(s), 0 escalation(s)', $this->reminders(), 'Waiting and Edited are late at the first level.');

        $admin = $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]);
        $this->actAs($admin);
        $reports = $this->service(ReportService::class);
        $result = $reports->run('workflows-review_times', [], 'en')['result'];
        $levels = [];
        foreach ($result->table('levels')?->rows->all() ?? [] as $row) {
            $levels[] = array_diff_key($row, ['plan' => 0, 'level_name' => 0]);
        }
        self::assertSame([
            ['level' => 1, 'started' => 5, 'approved' => 2, 'rejected' => 0, 'restarted' => 1, 'open' => 2, 'reminders' => 2, 'escalations' => 0, 'median' => 7200, 'p90' => 36000],
            ['level' => 2, 'started' => 2, 'approved' => 1, 'rejected' => 1, 'restarted' => 0, 'open' => 0, 'reminders' => 0, 'escalations' => 0, 'median' => 10800, 'p90' => 10800],
        ], $levels);
        $plans = iterator_to_array($result->table('plans')?->rows->all() ?? [], false);
        self::assertCount(1, $plans);
        self::assertSame(['rounds' => 4, 'approved' => 1, 'rejected' => 1, 'open' => 2, 'median' => 18000, 'p90' => 18000], array_diff_key($plans[0], ['plan' => 0]));
        self::assertSame('Post · The whole type · All languages', $plans[0]['plan']);
        self::assertSame([4, 1, 1, 18000], array_map(static fn($f): int|float|null => $f->value, $result->figures));
        self::assertSame([], iterator_to_array($reports->run('workflows-review_times', ['type' => 'page'], 'en')['result']->table('plans')?->rows->all() ?? [], false));

        // On the screen and in the menu for the administrator, not for an editor.
        $page = $this->ok($this->signedIn($admin)->get('/admin/reports/workflows-review_times'));
        self::assertStringContainsString('Review times', $page);
        self::assertStringContainsString('5 h', $page, 'Durations are shown in words.');
        self::assertSame(403, $this->signedIn($this->first)->get('/admin/reports/workflows-review_times')->getStatusCode());
        self::assertStringNotContainsString('workflows-review_times', (string) $this->signedIn($this->first)->get('/admin/reports')->getBody());

        // A deactivated module's report is gone.
        $this->actAs(null);
        $this->plugins()->deactivate('workflows');
        $this->next();
        self::assertSame(404, $this->signedIn($admin)->get('/admin/reports/workflows-review_times')->getStatusCode());
    }

    public function testAReportNeedsTheCapabilityAndThePluginsOwnPermission(): void
    {
        $refused = static function (callable $register): string {
            try {
                $register();
            } catch (CapabilityNotGrantedException) {
                return 'capability';
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }

            return 'accepted';
        };
        $without = new Registration('workflows', []);
        self::assertSame('capability', $refused(static fn() => $without->report('times', 'workflows.report.title', ReviewTimesReport::class, 'workflows.reports')));
        $with = new Registration('workflows', ['reports']);
        $with->permission('workflows.reports', ['en' => 'Reports'], false, ['administrator']);
        self::assertStringContainsString('one the plugin defines', $refused(static fn() => $with->report('times', 'workflows.report.title', ReviewTimesReport::class, 'audit.read')), 'A core permission is refused.');
        self::assertStringContainsString('must be a key of the plugin', $refused(static fn() => $with->report('times', 'reports.audit.title', ReviewTimesReport::class, 'workflows.reports')));
        self::assertStringContainsString('not a class of the plugin', $refused(static fn() => $with->report('times', 'workflows.report.title', \Cms\Report\Reports\AuditReport::class, 'workflows.reports')), 'A core report is refused.');
        self::assertStringContainsString('is not a report', $refused(static fn() => $with->report('times', 'workflows.report.title', Store::class, 'workflows.reports')));
        self::assertStringContainsString('Invalid report key', $refused(static fn() => $with->report('Times!', 'workflows.report.title', ReviewTimesReport::class, 'workflows.reports')));
        self::assertSame('accepted', $refused(static fn() => $with->report('times', 'workflows.report.title', ReviewTimesReport::class, 'workflows.reports')));
        self::assertStringContainsString('registered twice', $refused(static fn() => $with->report('times', 'workflows.report.title', ReviewTimesReport::class, 'workflows.reports')));
        self::assertSame([['key' => 'workflows-times', 'title' => 'workflows.report.title', 'class' => ReviewTimesReport::class, 'permission' => 'workflows.reports']], $with->reports);
    }

    public function testARejectionClosesTheRoundAndASubmissionStartsANewOne(): void
    {
        $this->plan('post', [[[$this->first]], [[$this->second]]]);
        $item = $this->submitted('Tender');
        $this->actAs($this->first);
        $this->workflow()->apply($item->uuid, 'approve');
        $this->actAs($this->second);
        $this->workflow()->apply($item->uuid, 'reject', 'Add the deadline.');
        self::assertSame('rejected', $this->db->table('p_workflows_rounds')->first()['status'] ?? null);

        $this->actAs($this->writer);
        $this->workflow()->apply($item->uuid, 'submit');
        self::assertSame(2, $this->db->table('p_workflows_rounds')->count());
        self::assertSame(0, $this->round($item)['level'], 'The new round starts at the first level.');
    }

    public function testPublishingAroundTheReviewNeedsTheBypassPermission(): void
    {
        $this->plan('post', [[[$this->first]]]);
        $this->actAs($this->second);
        $draft = $this->content()->create('post', 'en', ['title' => 'Shortcut']);
        self::assertArrayNotHasKey('publish', $this->workflow()->available($draft));
        self::assertSame(['transition' => 'workflows.refused.review_required'], $this->errors(fn() => $this->workflow()->apply($draft->uuid, 'publish')));

        $this->actAs($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($draft->uuid, 'publish')->status, 'Administrators hold workflows.bypass.');
        $this->actAs($this->second);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($draft->uuid, 'publish')->status, 'A change to a published item is not reviewed (ADR-035).');

        $this->actAs($this->second);
        $page = $this->content()->create('page', 'en', ['title' => 'No plan for pages']);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($page->uuid, 'publish')->status, 'Types without a plan are not affected.');
    }

    public function testTheMostSpecificPlanApplies(): void
    {
        $this->actAs(null);
        $services = $this->content()->create('page', 'en', ['title' => 'Services']);
        $permits = $this->content()->create('page', 'en', ['title' => 'Permits', 'parent' => $services->uuid]);
        $khadamat = $this->content()->translate($services->uuid, 'ar');
        $this->plan('page', [[[$this->first]]]);
        $this->plan('page', [[[$this->second]]], section: $services->translationGroup);
        $this->plan('page', [[[$this->third]]], section: $services->translationGroup, language: 'ar');

        $this->actAs($this->writer);
        $deep = $this->content()->create('page', 'en', ['title' => 'Building permits', 'parent' => $permits->uuid]);
        $other = $this->content()->create('page', 'en', ['title' => 'About us']);
        $arabic = $this->content()->create('page', 'ar', ['title' => 'تصاريح', 'parent' => $khadamat->uuid]);
        foreach ([$deep, $other, $arabic] as $item) {
            $this->workflow()->apply($item->uuid, 'submit');
        }
        self::assertSame([$this->second->uuid], $this->round($deep)['levels'][0]['reviewers'], 'A section covers its descendants.');
        self::assertSame([$this->first->uuid], $this->round($other)['levels'][0]['reviewers']);
        self::assertSame([$this->third->uuid], $this->round($arabic)['levels'][0]['reviewers'], 'A language beats all languages.');
    }

    public function testAnItemSubmittedBeforeItsPlanExistedIsReviewedUnderIt(): void
    {
        $item = $this->submitted('Early bird');
        self::assertSame(0, $this->db->table('p_workflows_rounds')->count());
        $this->plan('post', [[[$this->first]], [[$this->second]]]);

        $this->actAs($this->second);
        self::assertSame(['transition' => 'workflows.refused.not_reviewer'], $this->errors(fn() => $this->workflow()->apply($item->uuid, 'approve')));
        $this->actAs($this->first);
        self::assertSame(ContentStatus::IN_REVIEW, $this->workflow()->apply($item->uuid, 'approve')->status);
        self::assertSame(1, $this->round($item)['level']);
        self::assertSame(['second@example.com'], $this->mailedTo());
    }

    public function testLateReviewersAreRemindedThenTheEscalationContactsAreTold(): void
    {
        $this->plan('post', [[[$this->first, $this->second], 1, 24]], escalation: [$this->third]);
        $item = $this->submitted('Late review');
        $this->mailer()->sent = [];

        $this->clock()->advance('+23 hours');
        self::assertSame('0 reminder(s), 0 escalation(s)', $this->reminders());
        foreach ([1, 2, 3] as $count) {
            $this->clock()->advance('+24 hours');
            self::assertSame('2 reminder(s), 0 escalation(s)', $this->reminders(), 'Reminder ' . $count);
            self::assertSame('0 reminder(s), 0 escalation(s)', $this->reminders(), 'Once per period.');
        }
        self::assertSame(3, $this->notifications($this->first, 'plugin.workflows.reminder'));
        self::assertStringStartsWith('Reminder: “Late review”', $this->lastSubject());

        $this->clock()->advance('+24 hours');
        self::assertSame('0 reminder(s), 1 escalation(s)', $this->reminders());
        self::assertSame('“Late review” has waited more than 96 hours at level 1 of 1', $this->lastSubject());
        self::assertSame(1, $this->notifications($this->third, 'plugin.workflows.escalated'));
        $this->clock()->advance('+48 hours');
        self::assertSame('0 reminder(s), 0 escalation(s)', $this->reminders(), 'Escalated once.');

        $this->actAs($this->first);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($item->uuid, 'approve')->status);
    }

    public function testTheQueueShowsWhatWaitsForTheSignedInReviewer(): void
    {
        $this->plan('post', [[[$this->first]], [[$this->second]]]);
        $item = $this->submitted('Queue item');

        $first = $this->signedIn($this->first);
        $html = $this->ok($first->get('/admin/ext/workflows/queue'));
        self::assertStringContainsString('Queue item', $html);
        self::assertStringContainsString('Level 1 of 2', $html);
        self::assertStringContainsString('/admin/content/post/' . $item->uuid, $html);
        self::assertStringNotContainsString('All reviews in progress', $html, 'Only managers see every review.');
        self::assertStringContainsString('Nothing is waiting for your review.', $this->ok($this->signedIn($this->second)->get('/admin/ext/workflows/queue')));

        $admin = $this->signedIn($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        $all = $this->ok($admin->get('/admin/ext/workflows/queue'));
        self::assertStringContainsString('All reviews in progress', $all);
        self::assertStringContainsString('Queue item', $all);
        self::assertSame(403, $this->signedIn($this->first)->get('/admin/ext/workflows')->getStatusCode(), 'Plans need workflows.manage.');
    }

    public function testThePlanFormWorksWithoutJavaScriptAndChecksItsInput(): void
    {
        $admin = $this->signedIn($this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));
        self::assertStringContainsString('There are no review plans yet.', $this->ok($admin->get('/admin/ext/workflows')));
        $form = $this->ok($admin->get('/admin/ext/workflows/new'));
        self::assertMatchesRegularExpression('/<option value="reusable_block" disabled>/', $form, 'A type without a review step cannot have a plan.');

        $added = $this->ok($admin->post('/admin/ext/workflows/new', ['type' => 'post', 'op' => 'add_level', 'levels' => [['reviewers' => [$this->first->uuid], 'required' => '1', 'hours' => '48']]]));
        self::assertStringContainsString('A level was added. Save the plan to keep it.', $added);
        self::assertMatchesRegularExpression('/id="l-1-name-en"[^>]*autofocus/', $added);
        self::assertSame(0, $this->db->table('p_workflows_plans')->count(), 'Only "save" stores.');

        $invalid = $admin->post('/admin/ext/workflows/new', ['type' => 'reusable_block', 'language' => 'fr', 'op' => 'save', 'levels' => [
            ['reviewers' => [], 'required' => '1', 'hours' => '48'],
            ['reviewers' => [$this->first->uuid], 'required' => '2', 'hours' => '721'],
        ]]);
        self::assertSame(422, $invalid->getStatusCode());
        $body = (string) $invalid->getBody();
        foreach (['Choose a content type whose workflow has a review step.', "Choose one of the site's languages.", 'Choose at least one reviewer.', 'The approvals needed must be between 1 and the number of reviewers.', 'Enter a number of hours from 1 to 720.'] as $message) {
            self::assertStringContainsString(htmlspecialchars($message, ENT_QUOTES), $body, $message);
        }
        $this->actAs(null);

        $suspended = $this->createUser('gone@example.com', [SystemRoles::EDITOR], status: \Cms\Auth\User\UserStatus::Suspended);
        $refused = $admin->post('/admin/ext/workflows/new', ['type' => 'post', 'op' => 'save', 'levels' => [['reviewers' => [$suspended->uuid], 'required' => '1', 'hours' => '48']]]);
        self::assertStringContainsString('Choose only active users.', (string) $refused->getBody());
        $this->actAs(null);

        $author = $this->createUser('author@example.com', [SystemRoles::AUTHOR]);
        $uuid = $this->plan('post', [[[$this->first, $author]]], names: ['en' => 'Legal', 'ar' => 'الشؤون القانونية']);
        $edit = $this->ok($admin->get('/admin/ext/workflows/' . $uuid));
        self::assertStringContainsString('value="Legal"', $edit);
        self::assertStringContainsString('these reviewers cannot publish', strtolower($edit), 'A reviewer who could not publish is pointed out.');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'workflows.plan_created')->count());

        $duplicate = $admin->post('/admin/ext/workflows/new', ['type' => 'post', 'op' => 'save', 'levels' => [['reviewers' => [$this->first->uuid], 'required' => '1', 'hours' => '48']]]);
        self::assertStringContainsString('Another plan already covers this type, section and language.', (string) $duplicate->getBody());
        $this->actAs(null);

        self::assertSame(303, $admin->post('/admin/ext/workflows/' . $uuid . '/delete')->getStatusCode());
        self::assertSame(0, $this->db->table('p_workflows_plans')->count());
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'workflows.plan_deleted')->count());
        self::assertSame(404, $admin->get('/admin/ext/workflows/' . $uuid)->getStatusCode());
    }

    public function testDeactivatingTheModuleRemovesTheControl(): void
    {
        $this->plan('post', [[[$this->first]]]);
        $this->actAs($this->second);
        $draft = $this->content()->create('post', 'en', ['title' => 'After the module']);
        self::assertSame(['transition' => 'workflows.refused.review_required'], $this->errors(fn() => $this->workflow()->apply($draft->uuid, 'publish')));

        $owner = $this->signedIn($this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));
        $screen = $this->ok($owner->get('/admin/extensions'));
        self::assertStringContainsString('Deactivating it removes that control.', $screen, 'The extensions screen warns before deactivation.');
        self::assertStringContainsString('items can then be published without the review it requires.', $screen);

        $this->actAs(null);
        $this->plugins()->deactivate('workflows');
        $this->next();
        $this->actAs($this->second);
        self::assertSame(ContentStatus::PUBLISHED, $this->workflow()->apply($draft->uuid, 'publish')->status, 'Deactivating the module relaxes the control (ADR-035).');
    }

    /**
     * Saves a plan through the admin form and returns its UUID. Each level
     * is [reviewers, required = 1, hours = 48].
     *
     * @param list<array{0: list<User>, 1?: int, 2?: int}> $levels
     * @param list<User> $escalation
     * @param array<string, string> $names the first level's names
     */
    private function plan(string $type, array $levels, ?string $section = null, string $language = '', array $escalation = [], array $names = []): string
    {
        $input = ['type' => $type, 'language' => $language, 'section' => $section ?? '', 'op' => 'save', 'levels' => [], 'escalation' => array_map(static fn(User $u): string => $u->uuid, $escalation)];
        foreach ($levels as $i => $level) {
            $input['levels'][] = [
                'name' => $i === 0 ? $names : [],
                'reviewers' => array_map(static fn(User $u): string => $u->uuid, $level[0]),
                'required' => (string) ($level[1] ?? 1),
                'hours' => (string) ($level[2] ?? 48),
            ];
        }
        $admin = $this->signedIn($this->createUser('planner' . bin2hex(random_bytes(3)) . '@example.com', [SystemRoles::ADMINISTRATOR]));
        $response = $admin->post('/admin/ext/workflows/new', $input);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $this->actAs(null);

        return substr($response->getHeaderLine('Location'), strlen('/admin/ext/workflows/'));
    }

    /** A post written by the contributor and submitted for review. */
    private function submitted(string $title): ContentItem
    {
        $this->actAs($this->writer);
        $item = $this->content()->create('post', 'en', ['title' => $title]);
        $this->mailer()->sent = [];
        $item = $this->workflow()->apply($item->uuid, 'submit');
        self::assertSame(ContentStatus::IN_REVIEW, $item->status);

        return $item;
    }

    private function workflow(): WorkflowService
    {
        return $this->service(WorkflowService::class);
    }

    /**
     * @return array{status: string, level: int, levels: list<array{reviewers: list<string>}>}
     */
    private function round(ContentItem $item): array
    {
        $row = $this->db->table('p_workflows_rounds')->where('item_uuid', $item->uuid)->orderBy('id', 'desc')->first();
        self::assertNotNull($row, 'The item has a review round.');
        $levels = json_decode(is_string($row['levels'] ?? null) ? $row['levels'] : '[]', true);
        self::assertIsArray($levels);
        $list = [];
        foreach ($levels as $level) {
            self::assertIsArray($level);
            self::assertIsArray($level['reviewers'] ?? null);
            $list[] = ['reviewers' => array_values(array_filter($level['reviewers'], is_string(...)))];
        }

        return ['status' => is_string($row['status'] ?? null) ? $row['status'] : '', 'level' => is_numeric($row['level'] ?? null) ? (int) $row['level'] : -1, 'levels' => $list];
    }

    /**
     * Who the mail sent since the last call went to, sorted; clears the outbox.
     *
     * @return list<string>
     */
    private function mailedTo(): array
    {
        $to = array_map(static fn(object $mail): string => $mail->to, $this->mailer()->sent);
        sort($to);
        $this->mailer()->sent = [];

        return $to;
    }

    private function lastSubject(): string
    {
        $mail = $this->mailer()->last();
        self::assertNotNull($mail, 'A mail was sent.');

        return $mail->subject;
    }

    private function notifications(User $user, string $type): int
    {
        return $this->db->table('notifications')->where('user_id', $user->id)->where('type', $type)->count();
    }

    private function reminders(): string
    {
        $this->actAs(null);
        $results = $this->service(Scheduler::class)->run(30, TaskRun::CRON, ['plugin.workflows.reminders']);
        self::assertNotNull($results);
        $run = $results['plugin.workflows.reminders'] ?? null;
        self::assertNotNull($run);
        self::assertSame('succeeded', $run['status'], (string) $run['error']);

        return (string) $run['summary'];
    }

    private function signedIn(User $user): TestClient
    {
        $client = $this->client();
        $this->signIn($client, $user);

        return $client;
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

    private function reload(ContentItem $item): ContentItem
    {
        $found = $this->service(ContentItemRepository::class)->findByUuid($item->uuid, true);
        self::assertNotNull($found);

        return $found;
    }

    private function ok(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $this->actAs(null);

        return $body;
    }
}
