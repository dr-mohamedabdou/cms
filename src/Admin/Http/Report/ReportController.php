<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Report;

use Cms\Admin\Http\AdminPage;
use Cms\Admin\Report\ReportPresenter;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Report\Export\GeneratorStream;
use Cms\Report\ExportTooLarge;
use Cms\Report\FilterParser;
use Cms\Report\ReportNotFound;
use Cms\Report\ReportRegistry;
use Cms\Report\ReportService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Reports → the list, one report with its filters, and table exports
 * (ADR-036). Each report checks its own permission in ReportService.
 */
final readonly class ReportController
{
    public const string PATH = '/admin/reports';
    private const array FILTER_FIELDS = ['from', 'to', 'group', 'type', 'language', 'days', 'action', 'actor_type', 'actor', 'subject_type'];

    public function __construct(
        private AdminPage $page,
        private ReportRegistry $registry,
        private ReportService $reports,
        private ReportPresenter $presenter,
        private ContentTypeRepository $types,
        private SiteContext $site,
        private TranslatorInterface $translator,
        private ResponseFactoryInterface $responses,
        private AuthorizerInterface $authorizer,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $reports = [];
        foreach ($this->registry->visible() as $definition) {
            $report = $this->registry->report($definition);
            $reports[] = [
                'key' => $definition->key,
                'title' => $definition->title,
                'description' => $report?->description() ?? '',
            ];
        }

        return $this->page->render($request, 'admin/reports/index.html.twig', [
            'page_title' => 'reports.title',
            'reports' => $reports,
            'locale' => $locale,
        ]);
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $key = $this->page->parameter($request, 'report');
        $locale = $this->page->locale($request);
        $input = $this->input($request);
        try {
            $run = $this->reports->run($key, $input, $locale);
        } catch (ReportNotFound) {
            throw new NotFoundHttpException();
        }
        $pages = [];
        foreach ($run['result']->tables as $table) {
            $page = $this->page->query($request, $table->key . '_page');
            $pages[$table->key] = preg_match('/^\d{1,6}$/D', $page) === 1 ? (int) $page : 1;
        }
        $definition = $run['definition'];
        $filters = $run['report']->filters();

        return $this->page->render($request, 'admin/reports/show.html.twig', [
            'page_title' => $definition->title,
            'breadcrumbs' => [['label' => $this->translator->translate('reports.title', [], $locale), 'path' => self::PATH], ['label' => $this->translator->translate($definition->title, [], $locale), 'path' => '']],
            'report' => ['key' => $definition->key, 'description' => $run['report']->description(), 'path' => self::PATH . '/' . $definition->key, 'export_sudo' => $definition->exportPermission !== null, 'can_export' => $definition->exportPermission === null || $this->authorizer->isAllowed($definition->exportPermission)],
            'filters' => $filters,
            'values' => $run['values'],
            'errors' => $run['errors'],
            'options' => $this->options($filters, $locale),
            'view' => $this->presenter->present($run['result'], $locale, $pages),
            'query' => $run['values'],
        ]);
    }

    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $key = $this->page->parameter($request, 'report');
        $definition = $this->registry->definition($key) ?? throw new NotFoundHttpException();
        if ($definition->exportPermission !== null && !$this->authorizer->isAllowed($definition->exportPermission)) {
            throw new AuthorizationException($definition->exportPermission);
        }
        $input = $this->input($request);
        $back = self::PATH . '/' . $key . $this->queryString($input);
        $self = self::PATH . '/' . $key . '/export' . $this->queryString($input + ['table' => $this->page->query($request, 'table'), 'format' => $this->page->query($request, 'format')]);
        if ($definition->exportPermission !== null && ($sudo = $this->page->requireSudo($request, $self)) !== null) {
            return $sudo;
        }
        try {
            $export = $this->reports->export($key, $this->page->query($request, 'table'), $this->page->query($request, 'format'), $input, $this->page->locale($request), ReportService::BROWSER_LIMIT);
        } catch (ReportNotFound) {
            throw new NotFoundHttpException();
        } catch (ExportTooLarge $e) {
            $this->page->flash($request, 'danger', 'reports.export.too_large', ['rows' => $e->rows, 'limit' => $e->limit]);

            return $this->page->redirect($request, $back);
        } catch (ValidationException) {
            $this->page->flash($request, 'danger', 'reports.export.invalid');

            return $this->page->redirect($request, $back);
        }

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', $export['content_type'])
            ->withHeader('Content-Disposition', 'attachment; filename="' . $export['filename'] . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withBody(new GeneratorStream($export['chunks']));
    }

    /**
     * @return array<string, string>
     */
    private function input(ServerRequestInterface $request): array
    {
        $input = [];
        foreach (self::FILTER_FIELDS as $field) {
            $value = $this->page->query($request, $field);
            if ($value !== '') {
                $input[$field] = mb_substr($value, 0, 128);
            }
        }

        return $input;
    }

    /**
     * @param array<string, string> $input
     */
    private function queryString(array $input): string
    {
        return $input === [] ? '' : '?' . http_build_query($input);
    }

    /**
     * Choices for the filter form.
     *
     * @param list<string> $filters
     *
     * @return array<string, list<array{value: string, label: string}>>
     */
    private function options(array $filters, string $locale): array
    {
        $options = [];
        if (in_array(ReportFilter::TYPE, $filters, true)) {
            $options['type'] = ['' => $this->translator->translate('reports.filter.all_types', [], $locale)];
            foreach ($this->types->all() as $type) {
                $options['type'][$type->key] = $type->plural($locale);
            }
        }
        if (in_array(ReportFilter::LANGUAGE, $filters, true)) {
            $options['language'] = ['' => $this->translator->translate('reports.filter.all_languages', [], $locale)];
            foreach ($this->site->languages as $code) {
                $options['language'][$code] = $code;
            }
        }
        if (in_array(ReportFilter::GROUP, $filters, true)) {
            foreach (['day', 'week', 'month'] as $group) {
                $options['group'][$group] = $this->translator->translate('reports.group.' . $group, [], $locale);
            }
        }
        if (in_array(ReportFilter::AUDIT, $filters, true)) {
            $options['actor_type'] = ['' => $this->translator->translate('reports.filter.all_actors', [], $locale)];
            foreach (FilterParser::actorTypes() as $type) {
                $options['actor_type'][$type] = $type;
            }
        }

        return array_map(static fn(array $choices): array => array_map(static fn(string $value, string $label): array => ['value' => $value, 'label' => $label], array_map('strval', array_keys($choices)), array_values($choices)), $options);
    }
}
