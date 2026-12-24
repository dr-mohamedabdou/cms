<?php

declare(strict_types=1);

namespace CmsUniversity;

/**
 * The module's content model (ADR-043): the programme type with its
 * academic units, levels and details, and the course type with its code,
 * hours and prerequisites. Defined again on upgrade, so a change here
 * reaches installed sites.
 */
final class Schema
{
    public const string PROGRAMME = 'uni_programme';
    public const string UNIT = 'academic_unit';
    public const string LEVEL = 'study_level';
    public const string PROGRAMME_GROUP = 'uni_programme_details';

    public const string COURSE = 'uni_course';
    public const string COURSE_GROUP = 'uni_course_details';

    /** Study modes, in the order shown, with their schema.org wording. */
    public const array MODES = [
        'full_time' => ['Full-time', 'دوام كامل', 'full-time'],
        'part_time' => ['Part-time', 'دوام جزئي', 'part-time'],
        'evening' => ['Evening', 'مسائي', 'evening'],
        'blended' => ['Blended', 'مدمج', 'blended'],
        'online' => ['Online', 'عن بُعد', 'online'],
    ];

    /** Languages of instruction; "other" has no language code. */
    public const array LANGUAGES = [
        'ar' => ['Arabic', 'العربية'],
        'en' => ['English', 'الإنجليزية'],
        'other' => ['Other languages', 'لغات أخرى'],
    ];

    /** Units of a programme's duration. */
    public const array UNITS = [
        'years' => ['Years', 'سنوات'],
        'semesters' => ['Semesters', 'فصول دراسية'],
        'months' => ['Months', 'أشهر'],
    ];

    /** What a tuition amount is charged for. */
    public const array PERIODS = [
        'year' => ['Per year', 'في السنة'],
        'semester' => ['Per semester', 'في الفصل الدراسي'],
        'credit' => ['Per credit hour', 'للساعة المعتمدة'],
        'total' => ['For the whole programme', 'للبرنامج كاملًا'],
    ];

    /** Months of intake, "01" to "12". */
    public const array MONTHS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12'];

    private function __construct() {}

    /**
     * The programme type. Its key differs from the old starter pack's
     * "program" type, and so does its address, so that a site that applied
     * that pack can activate the module and keep both.
     *
     * @return array<string, mixed>
     */
    public static function programme(): array
    {
        return [
            'key' => self::PROGRAMME,
            'name' => ['en' => 'Programme', 'ar' => 'برنامج دراسي'],
            'name_plural' => ['en' => 'Programmes', 'ar' => 'البرامج الدراسية'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'programme', 'ar' => 'برنامج'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'all', 'label' => ['en' => 'All programmes', 'ar' => 'كل البرامج'], 'where' => [], 'sort' => 'title'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function units(): array
    {
        return [
            'key' => self::UNIT,
            'name' => ['en' => 'Faculties and departments', 'ar' => 'الكليات والأقسام'],
            'hierarchical' => '1',
            'types' => [self::PROGRAMME],
            'url_base' => ['en' => 'academic-unit', 'ar' => 'الوحدة-الأكاديمية'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function levels(): array
    {
        return [
            'key' => self::LEVEL,
            'name' => ['en' => 'Study levels', 'ar' => 'المستويات الدراسية'],
            'hierarchical' => '0',
            'types' => [self::PROGRAMME],
            'url_base' => ['en' => 'study-level', 'ar' => 'المستوى-الدراسي'],
        ];
    }

    /**
     * The code, modes, languages and deadline are indexed: the finder looks
     * a programme up by its code and filters by mode and language, and the
     * deadlines block lists deadlines still ahead.
     *
     * @return array<string, mixed>
     */
    public static function programmeFields(): array
    {
        $field = self::field(...);

        return [
            'key' => self::PROGRAMME_GROUP,
            'name' => ['en' => 'Programme details', 'ar' => 'تفاصيل البرنامج'],
            'types' => [self::PROGRAMME],
            'position' => 'main',
            'fields' => [
                $field('code', 'text', 'Programme code', 'رمز البرنامج', ['indexed' => '1', 'translatable' => '0', 'config' => ['max_length' => 32], 'help' => ['en' => 'For example "BSC-CE". Visitors can find the programme by it.', 'ar' => 'مثل «BSC-CE». يستطيع الزوار العثور على البرنامج به.']]),
                $field('award', 'text', 'Award', 'الدرجة الممنوحة', ['config' => ['max_length' => 191], 'help' => ['en' => 'The qualification a graduate receives, such as "Bachelor of Science in Civil Engineering".', 'ar' => 'المؤهل الذي يحصل عليه الخريج، مثل «بكالوريوس العلوم في الهندسة المدنية».']]),
                $field('duration', 'number', 'Duration', 'المدة', ['translatable' => '0', 'config' => ['integer' => true, 'min' => 1, 'max' => 120]]),
                $field('duration_unit', 'select', 'Duration unit', 'وحدة المدة', ['translatable' => '0', 'config' => ['options' => self::options(self::UNITS)]]),
                $field('credits', 'number', 'Credit hours', 'الساعات المعتمدة', ['translatable' => '0', 'config' => ['integer' => true, 'min' => 0, 'max' => 1000]]),
                $field('modes', 'multi_select', 'Study modes', 'أنماط الدراسة', ['indexed' => '1', 'translatable' => '0', 'config' => ['options' => self::options(self::MODES)]]),
                $field('languages', 'multi_select', 'Languages of instruction', 'لغات التدريس', ['indexed' => '1', 'translatable' => '0', 'config' => ['options' => self::options(self::LANGUAGES)]]),
                $field('campus', 'text', 'Campus', 'الحرم الجامعي', ['config' => ['max_length' => 191]]),
                $field('accreditation', 'text', 'Accreditation', 'الاعتماد الأكاديمي', ['config' => ['max_length' => 255]]),
                $field('requirements', 'repeater', 'Entry requirements', 'شروط القبول', ['config' => ['max' => 30, 'fields' => [
                    $field('requirement', 'text', 'Requirement', 'الشرط', ['required' => '1', 'config' => ['max_length' => 255]]),
                    $field('note', 'text', 'Note', 'ملاحظة', ['config' => ['max_length' => 255]]),
                ]]]),
                $field('outcomes', 'repeater', 'Career outcomes', 'المسارات المهنية', ['config' => ['max' => 30, 'fields' => [
                    $field('outcome', 'text', 'Career', 'المسار', ['required' => '1', 'config' => ['max_length' => 191]]),
                ]]]),
                $field('tuition', 'repeater', 'Tuition', 'الرسوم الدراسية', ['help' => ['en' => 'Leave empty to show no tuition. The currency is set in the module\'s settings.', 'ar' => 'اتركها فارغة لعدم عرض الرسوم. تُضبط العملة في إعدادات الوحدة.'], 'config' => ['max' => 20, 'fields' => [
                    $field('label', 'text', 'Fee', 'البند', ['required' => '1', 'config' => ['max_length' => 191]]),
                    $field('amount', 'number', 'Amount', 'المبلغ', ['required' => '1', 'config' => ['min' => 0, 'max' => 1000000000]]),
                    $field('period', 'select', 'Charged', 'يُحتسب', ['config' => ['options' => self::options(self::PERIODS)]]),
                ]]]),
                $field('intakes', 'multi_select', 'Intakes', 'مواعيد الالتحاق', ['translatable' => '0', 'config' => ['options' => self::months()], 'help' => ['en' => 'The months in which new students start.', 'ar' => 'الأشهر التي يبدأ فيها الطلاب الجدد الدراسة.']]),
                $field('deadline', 'date', 'Application deadline', 'آخر موعد للتقديم', ['indexed' => '1', 'translatable' => '0', 'help' => ['en' => 'The last day to apply for the next intake. After that day the page says the deadline has passed.', 'ar' => 'آخر يوم للتقديم للدفعة القادمة. بعده تذكر الصفحة أن الموعد قد انقضى.']]),
                $field('apply_url', 'text', 'Application address', 'عنوان التقديم', ['translatable' => '0', 'config' => ['max_length' => 1000], 'help' => ['en' => 'An address that starts with https://. Visitors see an "Apply" button until the deadline passes.', 'ar' => 'عنوان يبدأ بـ https://. يرى الزوار زر «قدّم الآن» حتى ينقضي آخر موعد للتقديم.']]),
                $field('email', 'text', 'Admissions e-mail', 'البريد الإلكتروني للقبول', ['translatable' => '0', 'config' => ['max_length' => 191]]),
                $field('phone', 'text', 'Admissions telephone', 'هاتف القبول', ['translatable' => '0', 'config' => ['max_length' => 40]]),
                $field('study_plan', 'repeater', 'Study plan', 'الخطة الدراسية', ['help' => ['en' => 'One row for each year or semester, with its courses in order.', 'ar' => 'صف لكل سنة أو فصل دراسي، بمقرراته بالترتيب.'], 'config' => ['max' => 20, 'fields' => [
                    $field('period', 'text', 'Year or semester', 'السنة أو الفصل', ['required' => '1', 'config' => ['max_length' => 100]]),
                    $field('courses', 'relation', 'Courses', 'المقررات', ['config' => ['types' => [self::COURSE], 'max' => 20]]),
                ]]]),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function course(): array
    {
        return [
            'key' => self::COURSE,
            'name' => ['en' => 'Course', 'ar' => 'مقرر دراسي'],
            'name_plural' => ['en' => 'Courses', 'ar' => 'المقررات الدراسية'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'courses', 'ar' => 'المقررات'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'all', 'label' => ['en' => 'All courses', 'ar' => 'كل المقررات'], 'where' => [], 'sort' => 'code'],
            ],
        ];
    }

    /**
     * The course code is indexed: the course archive is in code order.
     *
     * @return array<string, mixed>
     */
    public static function courseFields(): array
    {
        $field = self::field(...);

        return [
            'key' => self::COURSE_GROUP,
            'name' => ['en' => 'Course details', 'ar' => 'تفاصيل المقرر'],
            'types' => [self::COURSE],
            'position' => 'main',
            'fields' => [
                $field('code', 'text', 'Course code', 'رمز المقرر', ['indexed' => '1', 'translatable' => '0', 'required' => '1', 'config' => ['max_length' => 32], 'help' => ['en' => 'For example "CE 101".', 'ar' => 'مثل «CE 101».']]),
                $field('credits', 'number', 'Credit hours', 'الساعات المعتمدة', ['translatable' => '0', 'config' => ['min' => 0, 'max' => 60]]),
                $field('lecture_hours', 'number', 'Lecture hours a week', 'ساعات المحاضرات أسبوعيًا', ['translatable' => '0', 'config' => ['min' => 0, 'max' => 60]]),
                $field('practical_hours', 'number', 'Practical hours a week', 'الساعات العملية أسبوعيًا', ['translatable' => '0', 'config' => ['min' => 0, 'max' => 60]]),
                $field('prerequisites', 'relation', 'Prerequisites', 'المتطلبات السابقة', ['config' => ['types' => [self::COURSE], 'max' => 10], 'help' => ['en' => 'Courses to pass first, in this language.', 'ar' => 'مقررات يلزم اجتيازها أولًا، بهذه اللغة.']]),
            ],
        ];
    }

    /**
     * @param array<string, array{0: string, 1: string}|array{0: string, 1: string, 2: string}> $choices
     *
     * @return list<array{value: string, label: array{en: string, ar: string}}>
     */
    private static function options(array $choices): array
    {
        $options = [];
        foreach ($choices as $value => $labels) {
            $options[] = ['value' => $value, 'label' => ['en' => $labels[0], 'ar' => $labels[1]]];
        }

        return $options;
    }

    /**
     * @return list<array{value: string, label: array{en: string, ar: string}}>
     */
    private static function months(): array
    {
        $options = [];
        foreach (self::MONTHS as $month) {
            $date = new \DateTimeImmutable('2026-' . $month . '-15');
            $options[] = ['value' => $month, 'label' => [
                'en' => $date->format('F'),
                'ar' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'][(int) $month - 1],
            ]];
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function field(string $key, string $type, string $en, string $ar, array $extra = []): array
    {
        return ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;
    }
}
