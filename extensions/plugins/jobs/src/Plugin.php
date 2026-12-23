<?php

declare(strict_types=1);

namespace CmsJobs;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * The Jobs module (ADR-038): vacancies are content of the type "job", with
 * their details in an indexed field group. The archive lists open
 * vacancies (closing today or later, or with no closing date) and closed
 * ones; the module adds the details to a vacancy's page, an openings
 * block, the closing date on list cards and JobPosting structured data
 * while a vacancy is open.
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->block(Blocks\OpeningsBlock::class);
        $plugin->block(Blocks\DetailsBlock::class);
        $plugin->twigFunction('openings', [Display::class, 'openings']);
        $plugin->twigFunction('details', [Display::class, 'details']);
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [Display::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [StructuredData::class, 'add']);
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
     * Vacancies stay when the module is removed; the type, taxonomy and
     * field group go only when none is left.
     */
    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    private function define(PluginContext $context): void
    {
        $model = $context->contentModel();
        $model->defineType(Schema::type());
        $model->defineTaxonomy(Schema::taxonomy());
        $model->defineFieldGroup(Schema::fields());
    }
}
