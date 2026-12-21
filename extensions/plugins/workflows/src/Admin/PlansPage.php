<?php

declare(strict_types=1);

namespace CmsWorkflows\Admin;

use Cms\Extension\Api\PluginContext;
use CmsWorkflows\PlanForm;
use CmsWorkflows\Store;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Review plans (permission workflows.manage).
 *
 * The plan form works without JavaScript: every button posts the whole
 * plan with an "op" (save, refresh, add_level, remove_level:i). Only
 * "save" stores it; the others show the changed plan again, unsaved.
 *
 * @phpstan-import-type Plan from Store
 */
final class PlansPage
{
    private const string BASE = '/admin/ext/workflows';

    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $context->http()->admin($request, '@workflows/admin/plans.html.twig', [
            'plans' => (new Store($context))->plans(),
            'types' => self::typeNames($context),
        ]);
    }

    public function create(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $this->handle($request, $context, PlanForm::blank());
    }

    public function edit(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $plan = (new Store($context))->plan($context->http()->parameter($request, 'plan'));
        if ($plan === null) {
            return $this->missing($request, $context);
        }

        return $this->handle($request, $context, $plan);
    }

    public function delete(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $http = $context->http();
        $store = new Store($context);
        $plan = $store->plan($http->parameter($request, 'plan'));
        if ($plan === null) {
            return $this->missing($request, $context);
        }
        if ($request->getMethod() === 'POST') {
            $store->deletePlan($plan['uuid']);
            $context->audit()->record('plan_deleted', 'plan', $plan['uuid'], ['type' => $plan['type'], 'section' => $plan['section'], 'language' => $plan['language']]);
            $http->flash($request, 'success', 'workflows.deleted');

            return $http->redirect($request, self::BASE);
        }

        return $http->admin($request, '@workflows/admin/delete.html.twig', ['plan' => $plan, 'types' => self::typeNames($context)]);
    }

    /**
     * @param Plan $plan
     */
    private function handle(ServerRequestInterface $request, PluginContext $context, array $plan): ResponseInterface
    {
        $http = $context->http();
        if ($request->getMethod() !== 'POST') {
            return $this->form($request, $context, $plan, [], null);
        }
        $body = $request->getParsedBody();
        $form = new PlanForm($context);
        $plan = $form->read(is_array($body) ? $body : [], $plan);
        $sections = self::sections($context, $plan);
        $op = $http->input($request, 'op');

        if ($op === 'save') {
            $store = new Store($context);
            $errors = $form->errors($plan, $context->content()->types(), $sections, $store->plans());
            if ($errors !== []) {
                return $this->form($request, $context, $plan, $errors, null, 422);
            }
            $plan['section_title'] = null;
            foreach ($sections as $section) {
                if ($section['group'] === $plan['section']) {
                    $plan['section_title'] = $section['title'];
                }
            }
            $new = $plan['uuid'] === '';
            $uuid = $store->savePlan($plan);
            $context->audit()->record($new ? 'plan_created' : 'plan_saved', 'plan', $uuid, [
                'type' => $plan['type'],
                'section' => $plan['section'],
                'language' => $plan['language'],
                'levels' => count($plan['levels']),
            ]);
            $http->flash($request, 'success', 'workflows.saved');

            return $http->redirect($request, self::BASE . '/' . $uuid);
        }

        $notice = null;
        $focus = null;
        $levels = $plan['levels'];
        if ($op === 'add_level') {
            if (count($levels) < PlanForm::MAX_LEVELS) {
                $levels[] = PlanForm::level();
                $focus = count($levels) - 1;
                $notice = 'workflows.notice.added';
            } else {
                $notice = 'workflows.error.levels';
            }
        } elseif (preg_match('/^remove_level:(\d)$/D', $op, $match) === 1 && isset($levels[(int) $match[1]]) && count($levels) > 1) {
            array_splice($levels, (int) $match[1], 1);
            $notice = 'workflows.notice.removed';
            $focus = min((int) $match[1], count($levels) - 1);
        } elseif ($op === 'refresh') {
            $notice = 'workflows.notice.refreshed';
        }
        $plan['levels'] = $levels;

        return $this->form($request, $context, $plan, [], $notice, 200, $focus);
    }

    /**
     * @param Plan $plan
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, PluginContext $context, array $plan, array $errors, ?string $notice, int $status = 200, ?int $focus = null): ResponseInterface
    {
        $types = $context->content()->types();

        return $context->http()->admin($request, '@workflows/admin/plan.html.twig', [
            'plan' => $plan,
            'errors' => $errors,
            'notice' => $notice,
            'focus' => $focus,
            'types' => $types,
            'sections' => self::sections($context, $plan),
            'users' => $context->users()->search('', PlanForm::USERS),
            'languages' => $context->site()->languages,
            'max_levels' => PlanForm::MAX_LEVELS,
            'max_hours' => PlanForm::MAX_HOURS,
            'powerless' => $plan['uuid'] !== '' && $errors === [] ? (new PlanForm($context))->powerless($plan) : [],
        ], $status);
    }

    /**
     * The sections a plan of this type can be limited to: the type's items
     * in tree order, titled in the plan's language (or the default one).
     *
     * @param Plan $plan
     *
     * @return list<array{uuid: string, group: string, title: string, depth: int}>
     */
    private static function sections(PluginContext $context, array $plan): array
    {
        foreach ($context->content()->types() as $type) {
            if ($type['key'] === $plan['type'] && $type['hierarchical']) {
                return $context->content()->outline($type['key'], $plan['language'] ?? $context->site()->defaultLanguage);
            }
        }

        return [];
    }

    /**
     * @return array<string, array<string, string>> type key => names by language
     */
    private static function typeNames(PluginContext $context): array
    {
        $names = [];
        foreach ($context->content()->types() as $type) {
            $names[$type['key']] = $type['name'];
        }

        return $names;
    }

    private function missing(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        return $context->http()->admin($request, '@workflows/admin/missing.html.twig', [], 404);
    }
}
