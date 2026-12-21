<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;
use CmsForms\Admin\FormsPage;
use CmsForms\Admin\SubmissionsPage;

/**
 * The forms module (ADR-033): a first-party plugin that uses only the public
 * plugin API.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->permission('forms.manage', ['en' => 'Build and edit forms', 'ar' => 'إنشاء النماذج وتحريرها'], false, ['administrator', 'editor']);
        $plugin->permission('forms.submissions', ['en' => 'Read, export and delete form submissions (personal data)', 'ar' => 'قراءة إرسالات النماذج وتصديرها وحذفها (بيانات شخصية)'], true, ['administrator']);

        // Static paths first: a placeholder route must not shadow them.
        $plugin->adminRoute(['GET'], '', [FormsPage::class, 'index'], 'forms.manage');
        $plugin->adminRoute(['GET', 'POST'], '/new', [FormsPage::class, 'create'], 'forms.manage');
        $plugin->adminRoute(['GET', 'POST'], '/{form}', [FormsPage::class, 'edit'], 'forms.manage');
        $plugin->adminRoute(['POST'], '/{form}/translate', [FormsPage::class, 'translate'], 'forms.manage');
        $plugin->adminRoute(['GET', 'POST'], '/{form}/delete', [FormsPage::class, 'delete'], 'forms.manage');
        $plugin->adminRoute(['GET'], '/{form}/submissions', [SubmissionsPage::class, 'index'], 'forms.submissions');
        $plugin->adminRoute(['GET'], '/{form}/export', [SubmissionsPage::class, 'export'], 'forms.submissions');
        $plugin->adminRoute(['POST'], '/{form}/clear', [SubmissionsPage::class, 'clear'], 'forms.submissions');
        $plugin->adminRoute(['GET'], '/{form}/submissions/{submission}', [SubmissionsPage::class, 'show'], 'forms.submissions');
        $plugin->adminRoute(['POST'], '/{form}/submissions/{submission}/delete', [SubmissionsPage::class, 'remove'], 'forms.submissions');
        $plugin->adminMenu('forms', 'forms.menu', '/', 'forms.manage', 'main', 35);

        $plugin->publicRoute(['POST'], '/submit/{form}', [PublicForm::class, 'submit']);

        $plugin->block(FormBlock::class);
        $plugin->field(FormPickerField::class);
        $plugin->twigFunction('form', [PublicForm::class, 'render']);
        $plugin->twigFunction('choices', [self::class, 'choices']);
        $plugin->task('retention', 'daily', [self::class, 'prune']);
    }

    public function boot(PluginContext $context): void {}

    /**
     * Twig function forms_choices(): the forms the block's picker offers.
     *
     * @return list<array{value: string, label: string}>
     */
    public function choices(PluginContext $context): array
    {
        $choices = [];
        foreach ((new FormRepository($context))->all() as $form) {
            $choices[] = [
                'value' => $form['uuid'],
                'label' => $form['title'] . ' (' . $form['language'] . ')',
            ];
        }

        return $choices;
    }

    /**
     * Daily task: deletes submissions older than each form's retention
     * period (0 keeps them).
     */
    public function prune(PluginContext $context): string
    {
        $repository = new FormRepository($context);
        $now = $context->clock()->now();
        $deleted = 0;
        foreach ($repository->all() as $form) {
            $days = $form['settings']['retention_days'] ?? 0;
            if (!is_int($days) || $days <= 0) {
                continue;
            }
            $deleted += $repository->prune($form['id'], $now->modify('-' . $days . ' days'));
        }
        if ($deleted > 0) {
            $context->audit()->record('submissions_pruned', null, null, ['count' => $deleted]);
        }

        return sprintf('%d submission(s) deleted', $deleted);
    }
}
