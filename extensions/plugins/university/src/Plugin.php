<?php

declare(strict_types=1);

namespace CmsUniversity;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The university module (ADR-043): programmes are content of the type
 * "uni_programme", under faculties and departments and a study level, with
 * their award, duration, credits, modes, languages, requirements, tuition,
 * intakes, deadline and study plan; courses are content of the type
 * "uni_course", with their code, hours and prerequisites. The module adds
 * a programme finder, upcoming application deadlines, the details on each
 * page and EducationalOccupationalProgram and Course structured data.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public const string MANAGE = 'university.manage';

    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission(self::MANAGE, ['en' => 'Manage the university programmes settings', 'ar' => 'إدارة إعدادات البرامج الجامعية'], false, ['administrator']);
        $plugin->setting('currency', 'text', '', 3);
        $plugin->setting('show_tuition', 'bool', true);
        $plugin->adminRoute(['GET', 'POST'], '', [Admin\SettingsPage::class, 'handle'], self::MANAGE);
        $plugin->adminMenu('settings', 'university.menu', '', self::MANAGE, 'settings');
        $plugin->block(Blocks\ProgrammeDetailsBlock::class);
        $plugin->block(Blocks\StudyPlanBlock::class);
        $plugin->block(Blocks\CourseDetailsBlock::class);
        $plugin->block(Blocks\ProgrammeFinderBlock::class);
        $plugin->block(Blocks\DeadlinesBlock::class);
        $plugin->twigFunction('programme', [Display::class, 'programme']);
        $plugin->twigFunction('study_plan', [Display::class, 'studyPlan']);
        $plugin->twigFunction('course', [Display::class, 'course']);
        $plugin->twigFunction('finder', [Finder::class, 'finder']);
        $plugin->twigFunction('deadlines', [Deadlines::class, 'deadlines']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [Display::class, 'structuredData']);
        $plugin->hook(Filters::HOOK_CARD_META, [Display::class, 'card']);
    }

    public function boot(PluginContext $context): void {}

    public function install(PluginContext $context): void
    {
        $this->define($context);
    }

    public function upgrade(PluginContext $context, string $fromVersion): void
    {
        $this->define($context);
    }

    /**
     * Programmes and courses stay when the module is removed; the types,
     * taxonomies and field groups go only when no item is left.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        // Courses first: the programme's study plan refers to them.
        $model->defineType(Schema::course());
        $model->defineFieldGroup(Schema::courseFields());
        $model->defineType(Schema::programme());
        $model->defineTaxonomy(Schema::units());
        $model->defineTaxonomy(Schema::levels());
        $model->defineFieldGroup(Schema::programmeFields());
    }
}
