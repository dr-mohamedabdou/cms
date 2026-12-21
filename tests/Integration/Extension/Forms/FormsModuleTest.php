<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Forms;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\I18n\LanguageRepository;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;
use Cms\Tests\Integration\Extension\ExtensionTestCase;
use Cms\Tests\Support\TestClient;
use Cms\Tests\Support\ThemeFixtures;
use Psr\Http\Message\ResponseInterface;

/**
 * The forms module (ADR-033) end to end: the builder, the public form and
 * its submission, spam protection, the rate limit, translations, stored
 * submissions with their permission, the CSV export and retention.
 */
final class FormsModuleTest extends ExtensionTestCase
{
    private const array CONTACT = [
        ['type' => 'paragraph', 'key' => 'intro', 'text' => "We answer within two days.\nThank you."],
        ['type' => 'text', 'key' => 'name', 'label' => 'Your name', 'help' => 'As you would like us to address you', 'required' => '1', 'autocomplete' => 'name', 'max' => '80'],
        ['type' => 'email', 'key' => 'email', 'label' => 'E-mail', 'required' => '1', 'autocomplete' => 'email'],
        ['type' => 'select', 'key' => 'topic', 'label' => 'Topic', 'options' => "Visits\r\nPress\r\nOther"],
        ['type' => 'checkboxes', 'key' => 'days', 'label' => 'Days', 'options' => "Monday\nFriday"],
        ['type' => 'textarea', 'key' => 'message', 'label' => 'Message', 'required' => '1'],
        ['type' => 'consent', 'key' => 'privacy', 'label' => 'I agree to the privacy notice', 'required' => '1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('languages')->where('code', 'ar')->update(['is_enabled' => true]);
        $this->service(LanguageRepository::class)->forget();
        $this->placePlugin(self::MODULES . '/forms');
        $this->plugins()->install('forms');
        $this->plugins()->activate('forms');
        $this->next();
        $this->app->boot();
        ThemeFixtures::installDefault($this->service(Paths::class)->extensions('themes'));
    }

    public function testAnEditorBuildsAFormAndAVisitorSendsIt(): void
    {
        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        self::assertStringContainsString('There are no forms yet.', $this->ok($editor->get('/admin/ext/forms')));
        $uuid = $this->createForm($editor, 'Contact us');
        self::assertStringContainsString('This form has no fields yet.', $this->ok($editor->get('/admin/ext/forms/' . $uuid)));

        // Without JavaScript, every builder button posts the whole definition.
        $added = $this->ok($editor->post('/admin/ext/forms/' . $uuid, ['title' => 'Contact us', 'op' => 'add', 'add_type' => 'email']));
        self::assertStringContainsString('A field was added at the end. Save to keep it.', $added);
        self::assertStringContainsString('name="fields[0][type]" value="email"', $added);
        self::assertMatchesRegularExpression('/id="f-0-key" name="fields\[0\]\[key\]" type="text" value="field_1"[^>]*autofocus/', $added);
        $moved = $this->ok($editor->post('/admin/ext/forms/' . $uuid, ['title' => 'Contact us', 'op' => 'down:0', 'fields' => [
            ['type' => 'text', 'key' => 'first', 'label' => 'First'],
            ['type' => 'text', 'key' => 'second', 'label' => 'Second'],
        ]]));
        self::assertLessThan(strpos($moved, 'value="first"'), strpos($moved, 'value="second"'), 'The field moved down.');
        self::assertSame('[]', $this->db->table('p_forms_forms')->first()['fields'] ?? null, 'The builder buttons save nothing');

        $this->save($editor, $uuid, self::CONTACT, ['recipients' => "office@example.org\nhead@example.org", 'reply_to' => 'email', 'success_message' => 'Thanks, we will be in touch.']);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'forms.form_saved')->count());
        $index = $this->ok($editor->get('/admin/ext/forms'));
        self::assertStringContainsString('Contact us', $index);
        self::assertStringNotContainsString('/submissions', $index, 'Editors are not offered the submissions');

        $this->publishPage('contact', 'en', $uuid);
        $visitor = $this->client();
        $html = $this->ok($visitor->get('/contact'));
        $id = 'form-' . substr($uuid, 0, 8);
        self::assertStringContainsString('<form method="post" action="/forms/submit/' . $uuid . '"', $html);
        self::assertStringContainsString('aria-label="Contact us"', $html);
        self::assertStringContainsString('We answer within two days.<br>Thank you.', $html);
        self::assertMatchesRegularExpression('/<label[^>]*for="' . $id . '-name"[^>]*>Your name <span[^>]*>\(required\)<\/span><\/label>/', $html);
        self::assertMatchesRegularExpression('/id="' . $id . '-name"[^>]*autocomplete="name"/', $html);
        self::assertMatchesRegularExpression('/id="' . $id . '-name"[^>]*aria-describedby="' . $id . '-name-help"/', $html);
        self::assertStringContainsString('<legend', $html, 'Groups of choices are fieldsets');
        self::assertStringContainsString('name="f__website"', $html, 'The honeypot is there');
        self::assertNotSame('', $visitor->cookies()['cms_session'] ?? '', 'A page with a form starts a session, so it is never cached');

        $response = $this->submit($visitor, $html, [
            'f_name' => '  Hala  ', 'f_email' => 'hala@example.com', 'f_topic' => 'Press', 'f_days' => ['Friday'],
            'f_message' => "Line one\r\nLine two", 'f_privacy' => '1',
        ]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/contact#' . $id . '-status', $response->getHeaderLine('Location'));
        $after = $this->ok($visitor->get('/contact'));
        self::assertMatchesRegularExpression('/role="status" id="' . $id . '-status" tabindex="-1">Thanks, we will be in touch.</', $after);
        self::assertStringNotContainsString('<form method="post" action="/forms', $after, 'The confirmation replaces the form once');

        $rows = $this->db->table('p_forms_submissions')->get();
        self::assertCount(1, $rows);
        self::assertSame('en', $rows[0]['language']);
        self::assertAnswers(['name' => 'Hala', 'email' => 'hala@example.com', 'topic' => 'Press', 'days' => ['Friday'], 'message' => "Line one\nLine two", 'privacy' => '1'], $rows[0]['data']);
        self::assertArrayNotHasKey('ip', $rows[0], 'No address is stored');

        $sent = $this->mailer()->sent;
        self::assertCount(2, $sent);
        self::assertSame('office@example.org', $sent[0]->to);
        self::assertSame('New submission: Contact us (Test site)', $sent[0]->subject);
        self::assertStringContainsString("Your name: Hala\n", $sent[0]->text);
        self::assertStringContainsString("Message:\nLine one\nLine two\n", $sent[0]->text);
        self::assertStringContainsString("I agree to the privacy notice: Yes\n", $sent[0]->text);
        self::assertStringContainsString('Reply to: hala@example.com', $sent[0]->text);
    }

    public function testAnArabicFormUsesEveryFieldType(): void
    {
        $admin = $this->admin();
        $uuid = $this->createForm($admin, 'طلب خدمة', 'ar');
        $fields = [
            ['type' => 'paragraph', 'key' => 'note', 'text' => 'املأ الحقول المطلوبة.'],
            ['type' => 'text', 'key' => 'name', 'label' => 'الاسم', 'required' => '1', 'autocomplete' => 'name'],
            ['type' => 'email', 'key' => 'email', 'label' => 'البريد الإلكتروني', 'required' => '1'],
            ['type' => 'tel', 'key' => 'phone', 'label' => 'الهاتف', 'autocomplete' => 'tel'],
            ['type' => 'url', 'key' => 'site', 'label' => 'الموقع'],
            ['type' => 'number', 'key' => 'people', 'label' => 'عدد الأشخاص', 'min' => '1', 'max' => '20'],
            ['type' => 'date', 'key' => 'day', 'label' => 'التاريخ'],
            ['type' => 'textarea', 'key' => 'details', 'label' => 'التفاصيل', 'max' => '500'],
            ['type' => 'select', 'key' => 'city', 'label' => 'المدينة', 'options' => "الرياض\nجدة"],
            ['type' => 'radio', 'key' => 'contact', 'label' => 'طريقة التواصل', 'required' => '1', 'options' => "هاتف\nبريد"],
            ['type' => 'checkboxes', 'key' => 'topics', 'label' => 'المواضيع', 'options' => "زيارة\nشكوى"],
            ['type' => 'consent', 'key' => 'agree', 'label' => 'أوافق على الشروط', 'required' => '1'],
        ];
        self::assertCount(12, array_unique(array_column($fields, 'type')));
        $this->save($admin, $uuid, $fields, [], 'open', 'طلب خدمة');
        $this->publishPage('خدمة', 'ar', $uuid);

        $visitor = $this->client();
        $html = $this->ok($visitor->get('/ar/' . rawurlencode('خدمة')));
        $id = 'form-' . substr($uuid, 0, 8);
        foreach (['type="email"', 'type="tel"', 'type="url"', 'inputmode="decimal"', 'type="date"', '<textarea', '<select', 'type="radio"', 'type="checkbox"', 'name="f_topics[]"'] as $markup) {
            self::assertStringContainsString($markup, $html, $markup);
        }
        self::assertMatchesRegularExpression('/<fieldset[^>]*>\s*<legend[^>]*>طريقة التواصل/u', $html);

        $this->submit($visitor, $html, [
            'f_name' => 'هالة', 'f_email' => 'hala@example.com', 'f_phone' => '+٩٦٦ ٥٠ ١٢٣ ٤٥٦٧', 'f_site' => 'https://example.com/',
            'f_people' => '٣', 'f_day' => '2026-12-30', 'f_details' => 'تفاصيل', 'f_city' => 'جدة', 'f_contact' => 'بريد',
            'f_topics' => ['زيارة', 'شكوى'], 'f_agree' => '1',
        ]);
        self::assertStringContainsString('id="' . $id . '-status"', $this->ok($visitor->get('/ar/' . rawurlencode('خدمة'))));
        $row = $this->db->table('p_forms_submissions')->first();
        self::assertAnswers([
            'name' => 'هالة', 'email' => 'hala@example.com', 'phone' => '+966 50 123 4567', 'site' => 'https://example.com/', 'people' => '3',
            'day' => '2026-12-30', 'details' => 'تفاصيل', 'city' => 'جدة', 'contact' => 'بريد', 'topics' => ['زيارة', 'شكوى'], 'agree' => '1',
        ], $row['data'] ?? null, 'Arabic-Indic digits are stored as ASCII digits');
    }

    public function testInvalidInputComesBackWithErrorsAndWhatWasTyped(): void
    {
        $uuid = $this->contactForm();
        $visitor = $this->client();
        $html = $this->ok($visitor->get('/contact'));
        $id = 'form-' . substr($uuid, 0, 8);

        $response = $this->submit($visitor, $html, ['f_name' => 'Hala', 'f_email' => 'not an address', 'f_topic' => 'Hacked', 'f_days' => ['Sunday']]);
        self::assertSame('/contact#' . $id . '-errors', $response->getHeaderLine('Location'));
        $again = $this->ok($visitor->get('/contact'));
        self::assertStringContainsString('id="' . $id . '-errors" tabindex="-1"', $again);
        self::assertStringContainsString('There are 5 problems with what you entered:', $again);
        self::assertStringContainsString('<a href="#' . $id . '-email">E-mail: Enter an e-mail address, such as name@example.com.</a>', $again);
        self::assertStringContainsString('Choose one of the options offered.', $again);
        self::assertStringContainsString('Tick this box to send the form.', $again);
        self::assertMatchesRegularExpression('/id="' . $id . '-email"[^>]*value="not an address"[^>]*aria-invalid="true"/s', $again);
        self::assertMatchesRegularExpression('/id="' . $id . '-email"[^>]*aria-describedby="' . $id . '-email-error"/s', $again);
        self::assertSame(0, $this->rows('submissions'));
        self::assertSame([], $this->mailer()->sent);

        $fresh = $this->ok($visitor->get('/contact'));
        self::assertStringNotContainsString('not an address', $fresh, 'Errors and values are shown once');
    }

    public function testSpamIsDroppedWithTheSameAnswer(): void
    {
        $uuid = $this->contactForm();
        $id = 'form-' . substr($uuid, 0, 8);
        $valid = ['f_name' => 'Bot', 'f_email' => 'bot@example.com', 'f_message' => 'Buy', 'f_privacy' => '1'];

        $bot = $this->client();
        $html = $this->ok($bot->get('/contact'));
        $response = $this->submit($bot, $html, $valid + ['f__website' => 'http://spam.example']);
        self::assertSame('/contact#' . $id . '-status', $response->getHeaderLine('Location'), 'The honeypot gets the success answer');
        self::assertStringContainsString('Thank you. Your message was sent.', $this->ok($bot->get('/contact')));

        $fast = $this->client();
        $html = $this->ok($fast->get('/contact'));
        $this->clock()->advance('+1 second');
        $response = $fast->post('/forms/submit/' . $uuid, $this->hidden($html) + $valid, false);
        self::assertSame('/contact#' . $id . '-status', $response->getHeaderLine('Location'), 'Faster than a person: the same answer');

        $direct = $this->client();
        $html = $this->ok($direct->get('/contact'));
        $direct->forgetCookies();
        $direct->startSession(['_csrf' => $this->hidden($html)['_csrf']]);
        $this->clock()->advance('+10 seconds');
        self::assertSame(303, $direct->post('/forms/submit/' . $uuid, $this->hidden($html) + $valid, false)->getStatusCode(), 'Never shown in this session: dropped');

        self::assertSame(0, $this->rows('submissions'));
        self::assertSame([], $this->mailer()->sent);
    }

    public function testAVisitorIsRateLimited(): void
    {
        $uuid = $this->contactForm();
        $id = 'form-' . substr($uuid, 0, 8);
        $visitor = $this->client();
        $valid = ['f_name' => 'Hala', 'f_email' => 'hala@example.com', 'f_message' => 'Hello', 'f_privacy' => '1'];
        for ($i = 1; $i <= 5; $i++) {
            $this->submit($visitor, $this->ok($visitor->get('/contact')), $valid);
            $this->ok($visitor->get('/contact')); // the confirmation
        }
        $response = $this->submit($visitor, $this->ok($visitor->get('/contact')), $valid);
        self::assertSame('/contact#' . $id . '-errors', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Too many submissions were sent from your connection.', $this->ok($visitor->get('/contact')));
        self::assertSame(5, $this->rows('submissions'));
    }

    public function testAClosedFormAcceptsNothingAndCsrfIsChecked(): void
    {
        $uuid = $this->contactForm();
        $visitor = $this->client();
        $html = $this->ok($visitor->get('/contact'));

        self::assertSame(419, $this->client()->post('/forms/submit/' . $uuid, ['f_name' => 'x'], false)->getStatusCode());
        self::assertSame(404, $visitor->post('/forms/submit/00000000-0000-4000-8000-000000000000', $this->hidden($html), false)->getStatusCode());

        $admin = $this->admin();
        $this->save($admin, $uuid, self::CONTACT, [], 'closed');
        $closed = $this->ok($this->client()->get('/contact'));
        self::assertStringContainsString('This form is closed and no longer accepts submissions.', $closed);
        self::assertStringNotContainsString('<form method="post" action="/forms', $closed);
        $this->submit($visitor, $html, ['f_name' => 'Hala', 'f_email' => 'hala@example.com', 'f_message' => 'Hello', 'f_privacy' => '1']);
        self::assertSame(0, $this->rows('submissions'));
    }

    public function testEachLanguageShowsItsOwnTranslation(): void
    {
        $uuid = $this->contactForm();
        $admin = $this->admin();
        // An Arabic page with the English form shows nothing until the form has an Arabic version.
        $this->publishPage('تواصل', 'ar', $uuid);
        self::assertStringNotContainsString('/forms/submit/', $this->ok($this->client()->get('/ar/' . rawurlencode('تواصل'))));

        $response = $admin->post('/admin/ext/forms/' . $uuid . '/translate', ['language' => 'ar']);
        self::assertSame(303, $response->getStatusCode());
        $arabic = substr($response->getHeaderLine('Location'), strlen('/admin/ext/forms/'));
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/D', $arabic);
        $refused = $admin->post('/admin/ext/forms/' . $uuid . '/translate', ['language' => 'ar']);
        self::assertSame('/admin/ext/forms/' . $uuid, $refused->getHeaderLine('Location'), 'A language has one version');
        self::assertSame(2, $this->rows('forms'));

        $fields = self::CONTACT;
        $fields[1]['label'] = 'اسمك';
        $this->save($admin, $arabic, $fields, [], 'open', 'تواصل معنا');
        $visitor = $this->client();
        $html = $this->ok($visitor->get('/ar/' . rawurlencode('تواصل')));
        self::assertStringContainsString('action="/forms/submit/' . $arabic . '"', $html);
        self::assertStringContainsString('aria-label="تواصل معنا"', $html);
        self::assertStringContainsString('اسمك <span', $html);
        self::assertStringContainsString('(مطلوب)', $html);
        self::assertStringContainsString('>إرسال</button>', $html);

        $this->submit($visitor, $html, ['f_name' => 'هالة', 'f_email' => 'hala@example.com', 'f_message' => 'مرحبًا', 'f_privacy' => '1']);
        self::assertStringContainsString('شكرًا لك. أُرسلت رسالتك.', $this->ok($visitor->get('/ar/' . rawurlencode('تواصل'))));
        $row = $this->db->table('p_forms_submissions')->first();
        self::assertSame('ar', $row['language'] ?? null);
    }

    public function testSubmissionsNeedTheirOwnPermissionAndExportSafely(): void
    {
        $uuid = $this->contactForm();
        $visitor = $this->client();
        $this->submit($visitor, $this->ok($visitor->get('/contact')), ['f_name' => '=HYPERLINK("http://evil.example","x")', 'f_email' => 'a@example.com', 'f_message' => "-2+3\nsecond", 'f_days' => ['Monday', 'Friday'], 'f_privacy' => '1']);
        self::assertSame(1, $this->rows('submissions'));

        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        foreach (['/submissions', '/export'] as $path) {
            self::assertSame(403, $editor->get('/admin/ext/forms/' . $uuid . $path)->getStatusCode());
        }
        self::assertSame(403, $editor->post('/admin/ext/forms/' . $uuid . '/clear', ['confirm' => '1'])->getStatusCode());

        $admin = $this->admin();
        $list = $this->ok($admin->get('/admin/ext/forms/' . $uuid . '/submissions'));
        self::assertStringContainsString('1 submission', $list);
        self::assertSame(1, preg_match('#/admin/ext/forms/' . $uuid . '/submissions/([0-9a-f-]{36})#', $list, $match));
        $one = $this->ok($admin->get('/admin/ext/forms/' . $uuid . '/submissions/' . $match[1]));
        self::assertStringContainsString('=HYPERLINK(&quot;http://evil.example&quot;,&quot;x&quot;)', $one);
        self::assertStringContainsString('-2+3<br>second', $one);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'forms.submission_viewed')->count());
        self::assertSame(404, $admin->get('/admin/ext/forms/' . $uuid . '/submissions/00000000-0000-4000-8000-000000000000')->getStatusCode());

        $export = $admin->get('/admin/ext/forms/' . $uuid . '/export');
        self::assertSame(200, $export->getStatusCode());
        self::assertSame('attachment; filename="form-' . substr($uuid, 0, 8) . '-' . $this->clock()->now()->format('Y-m-d') . '.csv"', $export->getHeaderLine('Content-Disposition'));
        $csv = (string) $export->getBody();
        self::assertStringStartsWith("\u{FEFF}Sent,Language,\"Your name\",E-mail,Topic,Days,Message,\"I agree to the privacy notice\"\n", $csv);
        self::assertStringContainsString('"\'=HYPERLINK(""http://evil.example"",""x"")"', $csv, 'Formulas are neutralised');
        self::assertStringContainsString("\"'-2+3\nsecond\"", $csv);
        self::assertStringContainsString('"Monday; Friday"', $csv);
        self::assertStringNotContainsString(',=', $csv);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'forms.submissions_exported')->count());

        // A form with submissions cannot be deleted; its submissions can.
        self::assertSame(303, $admin->post('/admin/ext/forms/' . $uuid . '/delete')->getStatusCode());
        self::assertSame(1, $this->rows('forms'));
        $admin->post('/admin/ext/forms/' . $uuid . '/clear');
        self::assertSame(1, $this->rows('submissions'), 'Deleting all needs the confirmation box');
        $admin->post('/admin/ext/forms/' . $uuid . '/clear', ['confirm' => '1']);
        self::assertSame(0, $this->rows('submissions'));
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'forms.submissions_deleted')->count());
        $admin->post('/admin/ext/forms/' . $uuid . '/delete');
        self::assertSame(0, $this->rows('forms'));
        self::assertSame(404, $admin->get('/admin/ext/forms/' . $uuid)->getStatusCode());
    }

    public function testTheBuilderRefusesInvalidDefinitions(): void
    {
        $admin = $this->admin();
        $uuid = $this->createForm($admin, 'Survey');
        $response = $admin->post('/admin/ext/forms/' . $uuid, ['title' => '', 'op' => 'save', 'fields' => [
            ['type' => 'text', 'key' => 'Name', 'label' => 'Name'],
            ['type' => 'text', 'key' => 'age', 'label' => 'Age', 'min' => '10', 'max' => '5'],
            ['type' => 'email', 'key' => 'age', 'label' => 'E-mail', 'autocomplete' => 'cc-number'],
            ['type' => 'radio', 'key' => 'pick', 'label' => 'Pick', 'options' => "A\nA"],
            ['type' => 'date', 'key' => 'day', 'label' => 'Day', 'max' => '3'],
            ['type' => 'script', 'key' => 'x', 'label' => '<b>x</b>'],
        ], 'settings' => ['recipients' => 'not-an-address', 'reply_to' => 'pick', 'retention_days' => '-4']]);
        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        foreach (['#title', '#f-0-key', '#f-1-max', '#f-2-key', '#f-2-autocomplete', '#f-3-options', '#f-4-max', '#s-recipients', '#s-reply_to', '#s-retention_days'] as $anchor) {
            self::assertStringContainsString('href="' . $anchor . '"', $html, $anchor);
        }
        self::assertStringContainsString('name="fields[5][type]" value="text"', $html, 'An unknown type falls back to text');
        self::assertStringNotContainsString('<b>x</b>', $html);
        self::assertSame([], self::decode($this->db->table('p_forms_forms')->first()['fields'] ?? null), 'Nothing was saved');

        self::assertSame(422, $admin->post('/admin/ext/forms/new', ['title' => 'X', 'language' => 'fr'])->getStatusCode());
        self::assertSame(422, $admin->post('/admin/ext/forms/' . $uuid, ['title' => 'Empty', 'op' => 'save'])->getStatusCode(), 'A form needs a field to fill in');
    }

    public function testThePickerOffersFormsAndRefusesAnythingElse(): void
    {
        $uuid = $this->contactForm();
        $page = $this->content()->create('page', 'en', ['title' => 'Picker', 'blocks' => [['type' => 'forms/form', 'attrs' => ['form' => $uuid]]]]);
        $html = $this->ok($this->admin()->get('/admin/content/page/' . $page->uuid));
        self::assertMatchesRegularExpression('/<option value="' . $uuid . '" selected>Contact us \(en\)<\/option>/', $html);

        $this->actAs(null);
        $this->expectException(ValidationException::class);
        $this->content()->create('page', 'en', ['title' => 'Bad', 'blocks' => [['type' => 'forms/form', 'attrs' => ['form' => '../../etc']]]]);
    }

    public function testOldSubmissionsArePrunedDaily(): void
    {
        $uuid = $this->contactForm(['retention_days' => '30']);
        $other = $this->createForm($this->admin(), 'Keep forever');
        $this->save($this->admin(), $other, self::CONTACT, ['retention_days' => '0'], 'open', 'Keep forever');
        foreach ([$uuid, $other] as $form) {
            $id = $this->db->table('p_forms_forms')->where('uuid', $form)->first()['id'] ?? 0;
            foreach ([$this->clock()->now()->modify('-31 days'), $this->clock()->now()->modify('-29 days')] as $i => $time) {
                $this->db->table('p_forms_submissions')->insert(['uuid' => sprintf('00000000-0000-4000-8000-%012d', $i + (int) (is_numeric($id) ? $id : 0) * 10), 'form_id' => $id, 'language' => 'en', 'data' => '{}', 'created_at' => $time->format('Y-m-d H:i:s.u')]);
            }
        }

        $this->actAs(null);
        $results = $this->service(Scheduler::class)->run(30, TaskRun::CRON, ['plugin.forms.retention']);
        self::assertNotNull($results);
        self::assertSame(3, $this->rows('submissions'), 'The 30-day form lost its 31-day-old submission; the other keeps both');
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'forms.submissions_pruned')->count());
    }

    /**
     * Creates the contact form, saves it and puts it on the published page /contact.
     *
     * @param array<string, string> $settings
     */
    private function contactForm(array $settings = []): string
    {
        $admin = $this->admin();
        $uuid = $this->createForm($admin, 'Contact us');
        $this->save($admin, $uuid, self::CONTACT, $settings);
        $this->publishPage('contact', 'en', $uuid);

        return $uuid;
    }

    private function admin(): TestClient
    {
        $client = $this->client();
        $email = 'admin' . bin2hex(random_bytes(3)) . '@example.com';
        $this->signIn($client, $this->createUser($email, [SystemRoles::ADMINISTRATOR]));

        return $client;
    }

    private function createForm(TestClient $client, string $title, string $language = 'en'): string
    {
        $response = $client->post('/admin/ext/forms/new', ['title' => $title, 'language' => $language]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());

        return substr($response->getHeaderLine('Location'), strlen('/admin/ext/forms/'));
    }

    /**
     * @param list<array<string, string>> $fields
     * @param array<string, string> $settings
     */
    private function save(TestClient $client, string $uuid, array $fields, array $settings = [], string $status = 'open', string $title = 'Contact us'): void
    {
        $response = $client->post('/admin/ext/forms/' . $uuid, ['title' => $title, 'status' => $status, 'op' => 'save', 'fields' => $fields, 'settings' => $settings + ['retention_days' => '365']]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $this->actAs(null);
    }

    private function publishPage(string $slug, string $language, string $form): void
    {
        $this->actAs(null);
        $page = $this->content()->create('page', $language, ['title' => $slug, 'slug' => $slug, 'blocks' => [
            ['type' => 'forms/form', 'attrs' => ['form' => $form]],
        ]]);
        $this->service(WorkflowService::class)->apply($page->uuid, 'publish');
    }

    /**
     * Posts the form shown in a page, as a person would after a while.
     *
     * @param array<string, mixed> $values
     */
    private function submit(TestClient $client, string $html, array $values): ResponseInterface
    {
        self::assertSame(1, preg_match('#action="(/forms/submit/[0-9a-f-]{36})"#', $html, $action), 'The page shows a form');
        $this->clock()->advance('+5 seconds');
        $response = $client->post($action[1] ?? '', $this->hidden($html) + $values, false);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $this->actAs(null);

        return $response;
    }

    /**
     * The hidden fields of the page's form (the CSRF token and the return path).
     *
     * @return array<string, string>
     */
    private function hidden(string $html): array
    {
        preg_match_all('#<input type="hidden" name="(_csrf|return)" value="([^"]*)">#', $html, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as $match) {
            $values[$match[1]] = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5);
        }
        self::assertArrayHasKey('_csrf', $values);

        return $values;
    }

    /**
     * The stored answers, whatever the key order: MySQL's JSON type sorts an
     * object's keys (MariaDB keeps them), and the screens and the CSV follow
     * the form's field order rather than the stored one.
     *
     * @param array<string, mixed> $expected
     */
    private static function assertAnswers(array $expected, mixed $json, string $message = ''): void
    {
        $actual = self::decode($json);
        self::assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual, $message);
    }

    private static function decode(mixed $json): mixed
    {
        self::assertIsString($json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function ok(ResponseInterface $response): string
    {
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode(), $body);
        $this->actAs(null);

        return $body;
    }

    private function rows(string $table): int
    {
        return $this->db->table('p_forms_' . $table)->count();
    }
}
