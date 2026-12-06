<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\Language;
use Cms\I18n\LanguageRepository;
use Cms\I18n\LanguageService;
use Cms\I18n\LocaleFormatter;
use Cms\View\PageRenderer;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Content languages and their formatting (ADR-024). Languages are never
 * deleted: content may still refer to them.
 */
final readonly class LanguageController
{
    private const array FIELDS = ['locale', 'name', 'native_name', 'direction', 'url_prefix', 'digits', 'calendar', 'date_format', 'sort'];

    public function __construct(
        private AdminPage $page,
        private LanguageRepository $languages,
        private LanguageService $service,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
        private PageRenderer $renderer,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $timezone = $this->renderer->timezone($request);
        $now = $this->clock->now();
        $rows = [];
        foreach ($this->languages->all() as $language) {
            $formatter = LocaleFormatter::forLanguage($language, $timezone);
            $rows[] = [
                'language' => $language,
                'sample' => $formatter->date($now, 'long') . ' · ' . $formatter->number(1234567.5, 1),
            ];
        }

        return $this->page->render($request, 'admin/languages/index.html.twig', [
            'page_title' => 'languages.title',
            'rows' => $rows,
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, [
            'code' => '', 'locale' => '', 'name' => '', 'native_name' => '', 'direction' => 'ltr', 'url_prefix' => '',
            'digits' => Language::DIGITS_LATIN, 'calendar' => Language::CALENDAR_GREGORIAN, 'date_format' => '', 'sort' => '100',
        ]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = ['code' => strtolower(trim($this->page->input($request, 'code')))] + $this->values($request);
        try {
            $language = $this->service->create($values);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'languages.created', ['name' => $language->name]);

        return $this->page->redirect($request, '/admin/languages');
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->target($request);

        return $this->form($request, $language, [
            'code' => $language->code, 'locale' => $language->locale, 'name' => $language->name,
            'native_name' => $language->nativeName, 'direction' => $language->direction, 'url_prefix' => $language->urlPrefix,
            'digits' => $language->digits, 'calendar' => $language->calendar, 'date_format' => $language->dateFormat ?? '',
            'sort' => (string) $language->sort,
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->target($request);
        $values = ['code' => $language->code] + $this->values($request);
        try {
            $this->service->update($language->code, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $language, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'languages.saved', ['name' => $language->name]);

        return $this->page->redirect($request, '/admin/languages');
    }

    public function enable(ServerRequestInterface $request): ResponseInterface
    {
        return $this->act($request, fn(Language $l) => $this->service->enable($l->code), 'languages.enabled');
    }

    public function disable(ServerRequestInterface $request): ResponseInterface
    {
        return $this->act($request, fn(Language $l) => $this->service->disable($l->code), 'languages.disabled');
    }

    public function makeDefault(ServerRequestInterface $request): ResponseInterface
    {
        return $this->act($request, fn(Language $l) => $this->service->makeDefault($l->code), 'languages.default_set');
    }

    /**
     * @param \Closure(Language): void $action
     */
    private function act(ServerRequestInterface $request, \Closure $action, string $message): ResponseInterface
    {
        $language = $this->target($request);
        try {
            $action($language);
            $this->page->flash($request, 'success', $message, ['name' => $language->name]);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error, ['name' => $language->name]);
            }
        }

        return $this->page->redirect($request, '/admin/languages');
    }

    /**
     * @return array<string, string>
     */
    private function values(ServerRequestInterface $request): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->page->input($request, $field);
        }

        return $values;
    }

    private function target(ServerRequestInterface $request): Language
    {
        return $this->languages->find($this->page->parameter($request, 'code')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?Language $language, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $t = fn(string $key): string => $this->translator->translate($key, [], $locale);
        $title = $language === null ? $t('languages.new') : $language->name;

        return $this->page->render($request, 'admin/languages/form.html.twig', [
            'page_title' => $language === null ? 'languages.new' : 'languages.edit',
            'heading' => $title,
            'breadcrumbs' => [['label' => $t('languages.title'), 'path' => '/admin/languages'], ['label' => $title, 'path' => '']],
            'language' => $language,
            'values' => $values,
            'errors' => $errors,
            'direction_options' => [
                ['value' => 'ltr', 'label' => $t('languages.direction.ltr')],
                ['value' => 'rtl', 'label' => $t('languages.direction.rtl')],
            ],
            'digit_options' => [
                ['value' => Language::DIGITS_LATIN, 'label' => $t('languages.digits.latn')],
                ['value' => Language::DIGITS_ARABIC, 'label' => $t('languages.digits.arab')],
            ],
            'calendar_options' => [
                ['value' => Language::CALENDAR_GREGORIAN, 'label' => $t('languages.calendar.gregorian')],
                ['value' => Language::CALENDAR_HIJRI, 'label' => $t('languages.calendar.islamic-umalqura')],
            ],
        ], $status);
    }
}
