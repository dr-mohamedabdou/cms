<?php

declare(strict_types=1);

/*
 * Public content for the end-to-end tests of the default theme (ADR-027):
 * pages and a post in English and Arabic, a front page, menus in the primary
 * and footer locations, sidebar blocks and a password-protected page. Runs as
 * the system actor after prepare.php has installed the site. Development and
 * CI only.
 */

use Cms\Content\ContentService;
use Cms\Content\Item\ContentItem;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\Actor;
use Cms\Foundation\Application;
use Cms\Media\MediaService;
use Cms\Menus\MenuRepository;
use Cms\Menus\MenuService;
use Cms\Menus\RegionService;
use Cms\Routing\ReadingSettingsService;
use Cms\Security\ActorContext;
use Cms\Seo\Redirect\RedirectService;

$root = dirname(__DIR__, 3);
$factory = require $root . '/bootstrap/app.php';
$app = $factory instanceof Closure ? $factory($root . '/public') : null;
if (!$app instanceof Application) {
    fwrite(STDERR, "The application could not be booted.\n");
    exit(1);
}
// Booted like the console, so active plugins (the workflows module's guard) take part.
$app->boot();
$app->make(ActorContext::class)->set(Actor::system('e2e-seed'));

$content = $app->make(ContentService::class);
$workflow = $app->make(WorkflowService::class);
$menus = $app->make(MenuService::class);
$regions = $app->make(RegionService::class);

$paragraph = static fn(string $text): array => ['type' => 'paragraph', 'attrs' => ['text' => $text]];
$heading = static fn(string $text): array => ['type' => 'heading', 'attrs' => ['text' => $text, 'level' => '2']];
$publish = static fn(ContentItem $item): ContentItem => $workflow->apply($item->uuid, 'publish');
$translate = static function (ContentItem $item, string $title, string $slug, array $blocks) use ($content, $publish): ContentItem {
    $translation = $content->translate($item->uuid, 'ar');

    return $publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => $title, 'slug' => $slug, 'blocks' => $blocks]));
};

$home = $publish($content->create('page', 'en', ['title' => 'Welcome to the Test Portal', 'slug' => 'welcome', 'blocks' => [
    $paragraph('Services, news and contact details for residents and businesses.'),
    $heading('What we do'),
    $paragraph('We publish public information in English and Arabic.'),
]]));
$translate($home, 'مرحبًا بكم في بوابة الاختبار', 'مرحبا', [
    $paragraph('الخدمات والأخبار وبيانات التواصل للمقيمين والشركات.'),
    $heading('ما نقوم به'),
    $paragraph('ننشر المعلومات العامة باللغتين العربية والإنجليزية.'),
]);
$about = $publish($content->create('page', 'en', ['title' => 'About us', 'slug' => 'about', 'excerpt' => 'Who we are.', 'blocks' => [
    $paragraph('The portal is run by the public communications office.'),
    $heading('Our mission'),
    $paragraph('Clear, accessible information for everyone.'),
]]));
$translate($about, 'من نحن', 'من-نحن', [
    $paragraph('يدير البوابة مكتب الاتصال العام.'),
    $heading('رسالتنا'),
    $paragraph('معلومات واضحة ومتاحة للجميع.'),
]);
$contact = $publish($content->create('page', 'en', ['title' => 'Contact', 'slug' => 'contact', 'blocks' => [$paragraph('Write to us at the address below.')]]));
$publish($content->create('page', 'en', ['title' => 'Staff notices', 'slug' => 'staff', 'visibility' => 'password', 'password' => 'harbour lights', 'blocks' => [$paragraph('Internal notices.')]]));
$post = $publish($content->create('post', 'en', ['title' => 'New opening hours', 'slug' => 'opening-hours', 'excerpt' => 'Longer hours from next month.', 'blocks' => [$paragraph('Offices open until six.')]]));
$translate($post, 'ساعات العمل الجديدة', 'ساعات-العمل', [$paragraph('تفتح المكاتب حتى السادسة.')]);

$app->make(ReadingSettingsService::class)->save($home->translationGroup, '10', false);

$main = $menus->create('en', ['key' => 'main', 'name' => 'Main']);
$menus->addItem($main->uuid, ['type' => 'url', 'url' => '/', 'label' => 'Home']);
$company = $menus->addItem($main->uuid, ['type' => 'content', 'target' => $about->uuid]);
$menus->addItem($main->uuid, ['type' => 'content', 'target' => $contact->uuid, 'parent' => $company->uuid]);
$menus->addItem($main->uuid, ['type' => 'archive', 'target' => 'post']);
$menus->assign('default', 'primary', 'en', $main->uuid);
// A translation copies the items, linked to the translated content; an
// item without a translation becomes a plain label, removed here.
$mainAr = $menus->create('ar', ['name' => 'الرئيسية'], $main->uuid);
foreach ($app->make(MenuRepository::class)->items($mainAr->id) as $item) {
    if ($item->type === 'url') {
        $menus->updateItem($item->uuid, ['type' => 'url', 'url' => '/ar', 'label' => 'الرئيسية', 'audience' => 'all']);
    } elseif ($item->type === 'label') {
        $menus->deleteItem($item->uuid);
    }
}
$menus->assign('default', 'primary', 'ar', $mainAr->uuid);
$footer = $menus->create('en', ['key' => 'footer', 'name' => 'Footer']);
$menus->addItem($footer->uuid, ['type' => 'content', 'target' => $contact->uuid]);
$menus->assign('default', 'footer', 'en', $footer->uuid);

$regions->save('default', 'sidebar', 'en', [$heading('Opening hours'), $paragraph('Sunday to Thursday, 8:00 to 15:00.')], ['all', 'all']);
$regions->save('default', 'sidebar', 'ar', [$heading('ساعات العمل'), $paragraph('من الأحد إلى الخميس، من 8:00 إلى 15:00.')], ['all', 'all']);

// A draft section for the review plan of specs/workflows.spec.js; drafts are not public.
$content->create('page', 'en', ['title' => 'Reviewed section', 'slug' => 'reviewed-section']);

// Events and vacancies for specs/events-jobs.spec.js
// (ADR-038), with dates counted from today in the site's time zone.
$today = $app->make(Psr\Clock\ClockInterface::class)->now()->setTimezone(new DateTimeZone($app->make(Cms\Contracts\Site\SiteContext::class)->timezone))->setTime(0, 0);
$local = static fn(string $modifier): string => $today->modify($modifier)->format('Y-m-d\TH:i');
$withArabic = static function (ContentItem $item, string $title, string $slug, string $excerpt, array $blocks, array $fields) use ($content, $publish): ContentItem {
    $translation = $content->translate($item->uuid, 'ar');
    $publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => $title, 'slug' => $slug, 'excerpt' => $excerpt, 'blocks' => $blocks, 'fields' => $fields]));

    return $item;
};
$withArabic(
    $publish($content->create('event', 'en', [
        'title' => 'Library late opening', 'slug' => 'library-late-opening', 'excerpt' => 'Talks and tours until ten.',
        'blocks' => [$paragraph('The library stays open late, with talks and guided tours.')],
        'fields' => ['start' => $local('+12 days 18:00'), 'end' => $local('+12 days 22:00'), 'venue' => 'Central library', 'address' => "1 Garden Street\nOld town", 'registration' => ['url' => 'https://tickets.example.test/library', 'text' => ''], 'cost' => 'Free'],
    ])),
    'أمسية المكتبة',
    'امسية-المكتبة',
    'محاضرات وجولات حتى العاشرة.',
    [$paragraph('تفتح المكتبة أبوابها مساءً مع محاضرات وجولات إرشادية.')],
    ['start' => $local('+12 days 18:00'), 'end' => $local('+12 days 22:00'), 'venue' => 'المكتبة المركزية', 'cost' => 'مجانًا'],
);
$publish($content->create('event', 'en', ['title' => 'Spring fair', 'slug' => 'spring-fair', 'excerpt' => 'Two days in the park.', 'fields' => ['start' => $local('+30 days'), 'end' => $local('+31 days 23:00'), 'all_day' => '1', 'venue' => 'City park']]));
$publish($content->create('event', 'en', ['title' => 'Winter concert', 'slug' => 'winter-concert', 'excerpt' => 'Last season.', 'fields' => ['start' => $local('-40 days 19:00'), 'end' => $local('-40 days 21:00'), 'venue' => 'Town hall']]));
$withArabic(
    $publish($content->create('job', 'en', [
        'title' => 'Records officer', 'slug' => 'records-officer', 'excerpt' => 'Keep the archive in order.',
        'blocks' => [$paragraph('You will catalogue and retrieve documents for every department.')],
        'fields' => ['closes' => $local('+20 days 23:59'), 'employment' => 'full_time', 'location' => 'City hall', 'salary' => 'Grade 7', 'reference' => 'REC-12', 'apply' => ['url' => 'mailto:jobs@example.test', 'text' => '']],
    ])),
    'موظف سجلات',
    'موظف-سجلات',
    'تنظيم الأرشيف.',
    [$paragraph('ستتولى فهرسة الوثائق واسترجاعها لجميع الإدارات.')],
    ['closes' => $local('+20 days 23:59'), 'employment' => 'full_time', 'location' => 'مبنى البلدية', 'reference' => 'REC-12', 'apply' => ['url' => 'mailto:jobs@example.test', 'text' => '']],
);
$publish($content->create('job', 'en', ['title' => 'Summer intern', 'slug' => 'summer-intern', 'excerpt' => 'Applications reviewed as they arrive.', 'fields' => ['employment' => 'internship']]));
$publish($content->create('job', 'en', ['title' => 'Driver', 'slug' => 'driver', 'excerpt' => 'This round is over.', 'fields' => ['closes' => $local('-3 days 12:00'), 'employment' => 'contract', 'apply' => ['url' => 'https://apply.example.test/driver', 'text' => 'Apply online']]]));
$publish($content->create('page', 'en', ['title' => 'What is on', 'slug' => 'whats-on', 'blocks' => [
    $heading('Coming up'),
    ['type' => 'events/upcoming', 'attrs' => ['count' => 5]],
    $heading('Vacancies'),
    ['type' => 'jobs/openings', 'attrs' => ['count' => 5]],
]]));

// Departments and people for specs/directory.spec.js (ADR-039), in English
// and Arabic; an Arabic item refers to Arabic departments and people.
$person = static function (string $title, string $sortName, string $slug, array $fields) use ($content, $publish): ContentItem {
    return $publish($content->create('person', 'en', ['title' => $title, 'slug' => $slug, 'excerpt' => is_string($fields['position'] ?? null) ? $fields['position'] : '', 'fields' => ['sort_name' => $sortName] + $fields]));
};
$arabic = static function (ContentItem $item, string $title, string $slug, array $fields, ?string $parent = null) use ($content, $publish): ContentItem {
    $translation = $content->translate($item->uuid, 'ar');
    $input = ['revision' => $translation->revisionCount, 'title' => $title, 'slug' => $slug, 'fields' => $fields];
    if ($parent !== null) {
        $input['parent'] = $parent;
    }

    return $publish($content->save($translation->uuid, $input));
};
$city = $publish($content->create('unit', 'en', ['title' => 'City administration', 'slug' => 'city-administration', 'menu_order' => 1, 'fields' => ['email' => 'city@example.test', 'phone' => '+966 11 555 0100', 'location' => "City hall\nFloor 2"]]));
$works = $publish($content->create('unit', 'en', ['title' => 'Public works', 'slug' => 'public-works', 'parent' => $city->uuid, 'menu_order' => 1, 'fields' => ['short_name' => 'PW']]));
$libraries = $publish($content->create('unit', 'en', ['title' => 'Libraries', 'slug' => 'libraries', 'parent' => $city->uuid, 'menu_order' => 2]));
$cityAr = $arabic($city, 'الإدارة العامة', 'الادارة-العامة', ['email' => 'city@example.test', 'location' => 'مبنى البلدية']);
$worksAr = $arabic($works, 'الأشغال العامة', 'الاشغال-العامة', ['short_name' => 'أ.ع'], $cityAr->uuid);
$librariesAr = $arabic($libraries, 'المكتبات', 'المكتبات', [], $cityAr->uuid);
$huda = $person('Huda Mansour', 'Mansour, Huda', 'huda-mansour', ['position' => 'City manager', 'unit' => [$city->uuid], 'head' => '1', 'email' => 'huda.mansour@example.test', 'phone' => '+966 11 555 0101', 'office' => 'City hall, room 201']);
$omar = $person('Omar Fathy', 'Fathy, Omar', 'omar-fathy', ['position' => 'Director of public works', 'unit' => [$works->uuid], 'head' => '1', 'manager' => [$huda->uuid]]);
$lina = $person('Lina Saeed', 'Saeed, Lina', 'lina-saeed', ['position' => 'Librarian', 'unit' => [$libraries->uuid], 'head' => '1', 'email' => 'lina.saeed@example.test']);
$adel = $person('Adel Nasr', 'Nasr, Adel', 'adel-nasr', ['position' => 'Site engineer', 'unit' => [$works->uuid], 'manager' => [$omar->uuid]]);
$hudaAr = $arabic($huda, 'هدى منصور', 'هدى-منصور', ['sort_name' => 'منصور، هدى', 'position' => 'مديرة المدينة', 'unit' => [$cityAr->uuid], 'head' => '1', 'email' => 'huda.mansour@example.test', 'phone' => '+966 11 555 0101']);
$omarAr = $arabic($omar, 'عمر فتحي', 'عمر-فتحي', ['sort_name' => 'فتحي، عمر', 'position' => 'مدير الأشغال العامة', 'unit' => [$worksAr->uuid], 'head' => '1', 'manager' => [$hudaAr->uuid]]);
$arabic($lina, 'لينا سعيد', 'لينا-سعيد', ['sort_name' => 'سعيد، لينا', 'position' => 'أمينة مكتبة', 'unit' => [$librariesAr->uuid], 'head' => '1']);
$arabic($adel, 'عادل نصر', 'عادل-نصر', ['sort_name' => 'أبو نصر، عادل', 'position' => 'مهندس موقع', 'unit' => [$worksAr->uuid], 'manager' => [$omarAr->uuid]]);
$staff = $publish($content->create('page', 'en', ['title' => 'Our staff', 'slug' => 'our-staff', 'blocks' => [
    $heading('Organization chart'),
    ['type' => 'directory/org_chart', 'attrs' => ['depth' => 3, 'show_heads' => true]],
    $heading('Find a colleague'),
    ['type' => 'directory/people', 'attrs' => ['count' => 20]],
]]));
$translation = $content->translate($staff->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'فريق العمل', 'slug' => 'فريق-العمل', 'blocks' => [
    $heading('الهيكل التنظيمي'),
    ['type' => 'directory/org_chart', 'attrs' => ['depth' => 3, 'show_heads' => true]],
    $heading('ابحث عن زميل'),
    ['type' => 'directory/people', 'attrs' => ['count' => 20]],
]]));

// Documents for specs/documents.spec.js (ADR-040): categories, a file, a
// document replaced by a newer one, in English and Arabic.
$terms = $app->make(TermService::class);
$policies = $terms->create('document_category', 'en', ['name' => 'Policies', 'slug' => 'policies']);
$hr = $terms->create('document_category', 'en', ['name' => 'Human resources', 'slug' => 'human-resources', 'parent' => $policies->uuid]);
$forms = $terms->create('document_category', 'en', ['name' => 'Forms', 'slug' => 'forms']);
$policiesAr = $terms->create('document_category', 'ar', ['name' => 'السياسات', 'slug' => 'السياسات'], $policies->uuid);
$hrAr = $terms->create('document_category', 'ar', ['name' => 'الموارد البشرية', 'slug' => 'الموارد-البشرية', 'parent' => $policiesAr->uuid], $hr->uuid);
$pdf = tempnam(sys_get_temp_dir(), 'e2e-doc');
file_put_contents($pdf, "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$file = $app->make(MediaService::class)->upload($pdf, 'leave-policy.pdf')->uuid;
$document = static function (string $title, string $slug, string $excerpt, array $fields, array $categories) use ($content, $publish): ContentItem {
    return $publish($content->create('document', 'en', ['title' => $title, 'slug' => $slug, 'excerpt' => $excerpt, 'fields' => $fields, 'terms' => ['document_category' => $categories]]));
};
$leave = $document('Leave policy', 'leave-policy', 'Annual, sick and family leave for all staff.', ['file' => $file, 'reference' => 'HR-POL-012', 'issued' => '2026-01-01', 'version' => '2.0', 'owner' => 'Human resources'], [$hr->uuid]);
$document('Leave policy (2022)', 'leave-policy-2022', 'The previous leave policy.', ['reference' => 'HR-POL-012', 'issued' => '2022-03-01', 'version' => '1.0', 'status' => 'superseded', 'replaced_by' => [$leave->uuid]], [$hr->uuid]);
$document('Code of conduct', 'code-of-conduct', 'How we work with each other and the public.', ['reference' => 'GOV-POL-001', 'issued' => '2025-01-15'], [$policies->uuid]);
$document('Building permit form', 'building-permit-form', 'Apply for a building permit.', ['reference' => 'F-BP-01', 'issued' => '2025-09-01'], [$forms->uuid]);
$translation = $content->translate($leave->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'سياسة الإجازات', 'slug' => 'سياسة-الاجازات', 'excerpt' => 'الإجازات السنوية والمرضية والعائلية لجميع الموظفين.', 'fields' => ['file' => $file, 'reference' => 'HR-POL-012', 'issued' => '2026-01-01', 'version' => '2.0', 'owner' => 'الموارد البشرية'], 'terms' => ['document_category' => [$hrAr->uuid]]]));
$library = $publish($content->create('page', 'en', ['title' => 'Document library', 'slug' => 'document-library', 'blocks' => [
    ['type' => 'documents/library', 'attrs' => ['count' => 20, 'include_old' => true]],
]]));
$translation = $content->translate($library->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'مكتبة الوثائق', 'slug' => 'مكتبة-الوثائق', 'blocks' => [
    ['type' => 'documents/library', 'attrs' => ['count' => 20, 'include_old' => true]],
]]));

// Pages for specs/advanced-seo.spec.js (ADR-041): questions as FAQ blocks,
// in English and Arabic, and a page the SEO audit finds problems on.
$faq = static fn(string $question, string $answer): array => ['type' => 'advanced_seo/faq', 'attrs' => ['question' => $question, 'answer' => $answer, 'level' => '3']];
$questions = $publish($content->create('page', 'en', ['title' => 'Frequently asked questions', 'slug' => 'questions', 'seo' => ['description' => 'Answers to the questions residents ask most about permits, fees and opening hours.'], 'blocks' => [
    $heading('Permits'),
    $faq('How long does a permit take?', 'Usually **ten** working days. See the [contact](/contact) page for urgent cases.'),
    $faq('Can I apply online?', 'Yes, for most permits.'),
]]));
$translation = $content->translate($questions->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'الأسئلة الشائعة', 'slug' => 'الأسئلة-الشائعة', 'blocks' => [
    $heading('التصاريح'),
    $faq('كم يستغرق إصدار التصريح؟', 'عادةً **عشرة** أيام عمل.'),
    $faq('هل يمكنني التقديم عبر الإنترنت؟', 'نعم، لمعظم التصاريح.'),
]]));
$publish($content->create('page', 'en', ['title' => 'Hi', 'slug' => 'seo-sample', 'blocks' => [
    $paragraph('Read the [old guide](/retired-guide) first.'),
]]));

// Services and tenders for specs/government.spec.js (ADR-042): categories,
// audiences, three services (one in Arabic too), a services page with the
// finder, an open and a closed tender and a tenders page.
$civil = $terms->create('service_category', 'en', ['name' => 'Civil records', 'slug' => 'civil-records']);
$licences = $terms->create('service_category', 'en', ['name' => 'Licences', 'slug' => 'licences']);
$building = $terms->create('service_category', 'en', ['name' => 'Building', 'slug' => 'building', 'parent' => $licences->uuid]);
$residents = $terms->create('service_audience', 'en', ['name' => 'Residents', 'slug' => 'residents']);
$businesses = $terms->create('service_audience', 'en', ['name' => 'Businesses', 'slug' => 'businesses']);
$civilAr = $terms->create('service_category', 'ar', ['name' => 'الأحوال المدنية', 'slug' => 'الأحوال-المدنية'], $civil->uuid);
$residentsAr = $terms->create('service_audience', 'ar', ['name' => 'المقيمون', 'slug' => 'المقيمون'], $residents->uuid);
$service = static function (string $title, string $slug, string $excerpt, array $fields, array $terms) use ($content, $publish): ContentItem {
    return $publish($content->create('gov_service', 'en', ['title' => $title, 'slug' => $slug, 'excerpt' => $excerpt, 'fields' => $fields, 'terms' => $terms]));
};
$renewal = $service('Renew an identity card', 'renew-identity-card', 'Renew your card before it expires.', [
    'code' => 'CIV-001',
    'steps' => [['title' => 'Sign in to the portal', 'description' => 'Use your national account.'], ['title' => 'Upload a photo'], ['title' => 'Collect the card']],
    'documents' => [['name' => 'The current card'], ['name' => 'A police report', 'note' => 'Only if the card was lost', 'optional' => true]],
    'duration' => 3, 'duration_unit' => 'working_days', 'channels' => ['online', 'centre'],
    'apply_url' => 'https://services.example.gov/id', 'phone' => '+000 800 000 000',
], ['service_category' => [$civil->uuid], 'service_audience' => [$residents->uuid]]);
$service('Apply for a building permit', 'building-permit', 'Permission to build or extend.', [
    'code' => 'BLD-020',
    'steps' => [['title' => 'Submit the drawings'], ['title' => 'Book an inspection']],
    'fees' => [['label' => 'Application', 'amount' => 300], ['label' => 'Inspection', 'amount' => 150.5]],
    'duration' => 10, 'duration_unit' => 'working_days', 'channels' => ['centre'],
], ['service_category' => [$building->uuid], 'service_audience' => [$residents->uuid, $businesses->uuid]]);
$service('Register a business', 'register-business', 'Register a new company.', [
    'code' => 'BUS-005', 'duration_unit' => 'immediate', 'channels' => ['online'],
    'fees' => [['label' => 'Registration', 'amount' => 1000]],
], ['service_category' => [$licences->uuid], 'service_audience' => [$businesses->uuid]]);
$translation = $content->translate($renewal->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'تجديد بطاقة الهوية', 'slug' => 'تجديد-الهوية', 'excerpt' => 'جدّد بطاقتك قبل انتهائها.', 'fields' => [
    'code' => 'CIV-001',
    'steps' => [['title' => 'سجّل الدخول إلى البوابة'], ['title' => 'ارفع صورة'], ['title' => 'استلم البطاقة']],
    'documents' => [['name' => 'البطاقة الحالية']],
    'duration' => 3, 'duration_unit' => 'working_days', 'channels' => ['online', 'centre'],
    'apply_url' => 'https://services.example.gov/id',
], 'terms' => ['service_category' => [$civilAr->uuid], 'service_audience' => [$residentsAr->uuid]]]));
$finder = $publish($content->create('page', 'en', ['title' => 'Services', 'slug' => 'services', 'blocks' => [
    ['type' => 'government/service_finder', 'attrs' => ['count' => 20]],
]]));
$translation = $content->translate($finder->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'الخدمات', 'slug' => 'الخدمات', 'blocks' => [
    ['type' => 'government/service_finder', 'attrs' => ['count' => 20]],
]]));
$day = static fn(string $modify): string => (new DateTimeImmutable('today 12:00', new DateTimeZone('UTC')))->modify($modify)->format('Y-m-d\TH:i:s\Z');
$publish($content->create('tender', 'en', ['title' => 'Road maintenance', 'slug' => 'road-maintenance', 'excerpt' => 'Resurfacing in the eastern district.', 'fields' => ['reference' => 'T-2026-014', 'issued' => '2026-12-01', 'closes' => $day('+21 days'), 'opening' => $day('+22 days'), 'fee' => 250]]));
$publish($content->create('tender', 'en', ['title' => 'Cleaning of offices', 'slug' => 'cleaning-offices', 'excerpt' => 'Daily cleaning for two years.', 'fields' => ['reference' => 'T-2026-003', 'issued' => '2026-02-15', 'closes' => $day('-60 days'), 'award' => 'Awarded to Example Facilities Ltd.']]));
$publish($content->create('page', 'en', ['title' => 'Tenders and bids', 'slug' => 'tenders-and-bids', 'blocks' => [
    $heading('Open tenders'),
    ['type' => 'government/tenders', 'attrs' => ['show' => 'open']],
    $heading('Closed tenders'),
    ['type' => 'government/tenders', 'attrs' => ['show' => 'closed']],
]]));

// Programmes and courses for specs/university.spec.js (ADR-043): a faculty
// with a department, two levels, four courses, three programmes (one with a
// passed deadline, one in Arabic too), and a Study page with the deadlines
// and the finder.
$engineering = $terms->create('academic_unit', 'en', ['name' => 'Faculty of Engineering', 'slug' => 'engineering']);
$civilDept = $terms->create('academic_unit', 'en', ['name' => 'Civil Engineering', 'slug' => 'civil', 'parent' => $engineering->uuid]);
$businessUnit = $terms->create('academic_unit', 'en', ['name' => 'Faculty of Business', 'slug' => 'business']);
$bachelor = $terms->create('study_level', 'en', ['name' => 'Bachelor', 'slug' => 'bachelor']);
$master = $terms->create('study_level', 'en', ['name' => 'Master', 'slug' => 'master']);
$engineeringAr = $terms->create('academic_unit', 'ar', ['name' => 'كلية الهندسة', 'slug' => 'الهندسة'], $engineering->uuid);
$bachelorAr = $terms->create('study_level', 'ar', ['name' => 'البكالوريوس', 'slug' => 'البكالوريوس'], $bachelor->uuid);
$course = static fn(string $title, string $slug, array $fields): ContentItem => $publish($content->create('uni_course', 'en', ['title' => $title, 'slug' => $slug, 'fields' => $fields]));
$calculus = $course('Calculus I', 'calculus-1', ['code' => 'MATH 101', 'credits' => 3, 'lecture_hours' => 3]);
$statics = $course('Statics', 'statics', ['code' => 'CE 201', 'credits' => 3, 'lecture_hours' => 2, 'practical_hours' => 2, 'prerequisites' => [$calculus->uuid]]);
$accounting = $course('Managerial Accounting', 'managerial-accounting', ['code' => 'MBA 501', 'credits' => 3]);
$strategy = $course('Strategic Management', 'strategic-management', ['code' => 'MBA 502', 'credits' => 3, 'prerequisites' => [$accounting->uuid]]);
$date = static fn(string $modify): string => (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify($modify)->format('Y-m-d');
$programme = static fn(string $title, string $slug, string $excerpt, array $fields, array $terms): ContentItem => $publish($content->create('uni_programme', 'en', ['title' => $title, 'slug' => $slug, 'excerpt' => $excerpt, 'fields' => $fields, 'terms' => $terms]));
$civilProgramme = $programme('BSc Civil Engineering', 'civil-engineering', 'Design the infrastructure of tomorrow.', [
    'code' => 'BSC-CE', 'award' => 'Bachelor of Science in Civil Engineering', 'duration' => 4, 'duration_unit' => 'years', 'credits' => 136,
    'modes' => ['full_time'], 'languages' => ['en'], 'intakes' => ['09'], 'deadline' => $date('+40 days'),
    'requirements' => [['requirement' => 'Secondary school certificate', 'note' => 'Science stream']],
    'outcomes' => [['outcome' => 'Site engineer']],
    'tuition' => [['label' => 'Tuition', 'amount' => 1200, 'period' => 'credit']],
    'apply_url' => 'https://apply.example.edu/civil', 'email' => 'admissions@example.edu',
    'study_plan' => [['period' => 'Year 1', 'courses' => [$calculus->uuid]], ['period' => 'Year 2', 'courses' => [$statics->uuid]]],
], ['academic_unit' => [$civilDept->uuid], 'study_level' => [$bachelor->uuid]]);
$programme('Master of Business Administration', 'mba', 'An evening programme for working professionals.', [
    'code' => 'MBA', 'award' => 'Master of Business Administration', 'duration' => 2, 'duration_unit' => 'years', 'credits' => 42,
    'modes' => ['evening', 'part_time'], 'languages' => ['en', 'ar'], 'intakes' => ['01', '09'], 'deadline' => $date('+20 days'),
    'apply_url' => 'https://apply.example.edu/mba',
    'study_plan' => [['period' => 'Semester 1', 'courses' => [$accounting->uuid]], ['period' => 'Semester 2', 'courses' => [$strategy->uuid]]],
], ['academic_unit' => [$businessUnit->uuid], 'study_level' => [$master->uuid]]);
$programme('BSc Surveying', 'surveying', 'Measure and map the land.', [
    'code' => 'BSC-SV', 'duration' => 8, 'duration_unit' => 'semesters', 'modes' => ['full_time'], 'languages' => ['ar'], 'deadline' => $date('-5 days'),
    'apply_url' => 'https://apply.example.edu/surveying',
], ['academic_unit' => [$engineering->uuid], 'study_level' => [$bachelor->uuid]]);
$translation = $content->translate($civilProgramme->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'بكالوريوس الهندسة المدنية', 'slug' => 'الهندسة-المدنية', 'excerpt' => 'صمّم البنية التحتية للمستقبل.', 'fields' => [
    'code' => 'BSC-CE', 'award' => 'بكالوريوس العلوم في الهندسة المدنية', 'duration' => 4, 'duration_unit' => 'years', 'credits' => 136,
    // The values every translation shares are sent again, or this save would empty them.
    'modes' => ['full_time'], 'languages' => ['en'], 'intakes' => ['09'], 'deadline' => $date('+40 days'),
    'apply_url' => 'https://apply.example.edu/civil', 'email' => 'admissions@example.edu',
    'study_plan' => [['period' => 'السنة الأولى', 'courses' => [$calculus->uuid]]],
], 'terms' => ['academic_unit' => [$engineeringAr->uuid], 'study_level' => [$bachelorAr->uuid]]]));
$studyBlocks = static fn(string $deadlines, string $find): array => [
    $heading($deadlines),
    ['type' => 'university/deadlines', 'attrs' => ['count' => 5]],
    $heading($find),
    ['type' => 'university/programme_finder', 'attrs' => ['count' => 20]],
];
$study = $publish($content->create('page', 'en', ['title' => 'Study', 'slug' => 'study', 'blocks' => $studyBlocks('Application deadlines', 'Find a programme')]));
$translation = $content->translate($study->uuid, 'ar');
$publish($content->save($translation->uuid, ['revision' => $translation->revisionCount, 'title' => 'الدراسة', 'slug' => 'الدراسة', 'blocks' => $studyBlocks('مواعيد التقديم', 'ابحث عن برنامج')]));

$redirects = $app->make(RedirectService::class);
$redirects->create(['source' => '/old-about', 'target' => '/about', 'status' => '301']);
$redirects->create(['source' => '/old-notices', 'status' => '410']);

// Links that normally arrive by e-mail, for the accessibility checks of the
// pages they open (public.spec.js): an invitation and a password reset. They
// are written next to the specs and never committed (.gitignore).
$invited = $app->make(Cms\Auth\InvitationService::class)->invite('waiting@example.test', 'Waiting Person', [Cms\Auth\Rbac\SystemRoles::AUTHOR]);
$member = $app->make(Cms\Auth\User\UserService::class)->create('member@example.test', 'Member Person', 'violet harbour meadow 17', [Cms\Auth\Rbac\SystemRoles::AUTHOR]);
$reset = $app->make(Cms\Auth\Token\UserTokens::class)->issue($member->id, Cms\Auth\Token\TokenType::PasswordReset);
file_put_contents($root . '/tests/e2e/.tokens.json', json_encode([
    'invite' => (string) parse_url($invited['url'], PHP_URL_PATH),
    'reset' => '/password/reset/' . $reset,
], JSON_THROW_ON_ERROR));
