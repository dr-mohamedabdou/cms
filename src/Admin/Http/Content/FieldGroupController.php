<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Field\FieldGroup;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Field\FieldTypeRegistry;
use Cms\Content\Schema\FieldGroupService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Field groups and their field definitions (`content_types.manage`,
 * ADR-025). Each field is a row of the form; the add, move and remove
 * buttons re-render the form without saving. Type options and the nested
 * fields of groups and repeaters are edited as JSON (config).
 */
final readonly class FieldGroupController
{
    private const string OP = '/^field-(add|up|down|remove)(?::(\d{1,3}))?$/D';

    public function __construct(
        private AdminPage $page,
        private FieldGroupRepository $groups,
        private FieldGroupService $service,
        private FieldTypeRegistry $fieldTypes,
        private ContentTypeRepository $types,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $names = [];
        foreach ($this->types->all() as $type) {
            $names[$type->key] = $type->plural($locale);
        }

        return $this->page->render($request, 'admin/schema/field_groups.html.twig', [
            'page_title' => 'schema.title',
            'tab' => 'field_groups',
            'groups' => $this->groups->all(),
            'type_names' => $names,
            'locale' => $locale,
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, ['key' => '', 'name' => [], 'types' => [], 'position' => 'main', 'sort' => '0', 'fields' => [self::emptyField()]]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = $this->values($request);
        if (($op = $this->page->input($request, 'op')) !== '' && $op !== 'save') {
            return $this->applyOperation($request, null, $values, $op);
        }
        try {
            $group = $this->service->create($values);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.group.created', ['name' => $group->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/field-groups/' . $group->key);
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $group = $this->target($request);
        $fields = [];
        foreach ($group->fields as $field) {
            $fields[] = [
                'key' => $field->key,
                'type' => $field->type,
                'label' => $field->label,
                'help' => $field->help,
                'config' => $field->config === [] ? '' : json_encode($field->config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'required' => $field->required,
                'translatable' => $field->translatable,
                'indexed' => $field->indexed,
            ];
        }

        return $this->form($request, $group, [
            'key' => $group->key, 'name' => $group->name, 'types' => $group->contentTypes, 'position' => $group->position,
            'sort' => (string) $group->sort, 'fields' => $fields,
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $group = $this->target($request);
        $values = ['key' => $group->key] + $this->values($request);
        if (($op = $this->page->input($request, 'op')) !== '' && $op !== 'save') {
            return $this->applyOperation($request, $group, $values, $op);
        }
        try {
            $this->service->update($group->key, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $group, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.group.saved', ['name' => $group->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/field-groups/' . $group->key);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $group = $this->target($request);
        $back = '/admin/schema/field-groups/' . $group->key;
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        try {
            $this->service->delete($group->key);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, $back);
        }
        $this->page->flash($request, 'success', 'schema.group.deleted', ['name' => $group->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/field-groups');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function applyOperation(ServerRequestInterface $request, ?FieldGroup $group, array $values, string $op): ResponseInterface
    {
        if (preg_match(self::OP, $op, $match) !== 1) {
            return $this->form($request, $group, $values);
        }
        /** @var list<array<string, mixed>> $fields */
        $fields = $values['fields'];
        $index = isset($match[2]) ? (int) $match[2] : -1;
        $focus = '';
        switch ($match[1]) {
            case 'add':
                $fields[] = self::emptyField();
                $focus = 'field-row-' . (count($fields) - 1);
                break;
            case 'remove':
                if (array_key_exists($index, $fields)) {
                    array_splice($fields, $index, 1);
                    $focus = $fields === [] ? 'fields-heading' : 'field-row-' . min($index, count($fields) - 1);
                }
                break;
            default:
                $target = $match[1] === 'up' ? $index - 1 : $index + 1;
                if (array_key_exists($index, $fields) && array_key_exists($target, $fields)) {
                    [$fields[$index], $fields[$target]] = [$fields[$target], $fields[$index]];
                    $focus = 'field-row-' . $target;
                }
        }
        $values['fields'] = array_values($fields);

        return $this->form($request, $group, $values, [], 200, $focus, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyField(): array
    {
        return ['key' => '', 'type' => 'text', 'label' => [], 'help' => [], 'config' => '', 'required' => false, 'translatable' => true, 'indexed' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private function values(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        $rows = is_array($body) && is_array($body['fields'] ?? null) ? array_values($body['fields']) : [];
        $fields = [];
        foreach (array_slice($rows, 0, 200) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $texts = static function (mixed $value): array {
                $map = [];
                foreach (is_array($value) ? $value : [] as $locale => $text) {
                    if (is_string($locale) && is_string($text)) {
                        $map[$locale] = $text;
                    }
                }

                return $map;
            };
            $fields[] = [
                'key' => is_string($row['key'] ?? null) ? strtolower(trim($row['key'])) : '',
                'type' => is_string($row['type'] ?? null) ? $row['type'] : '',
                'label' => $texts($row['label'] ?? null),
                'help' => $texts($row['help'] ?? null),
                'config' => is_string($row['config'] ?? null) ? $row['config'] : '',
                'required' => ($row['required'] ?? '') === '1',
                'translatable' => ($row['translatable'] ?? '1') === '1',
                'indexed' => ($row['indexed'] ?? '') === '1',
            ];
        }

        return [
            'key' => strtolower(trim($this->page->input($request, 'key'))),
            'name' => $this->page->inputMap($request, 'name'),
            'types' => $this->page->inputList($request, 'types'),
            'position' => $this->page->input($request, 'position'),
            'sort' => $this->page->input($request, 'sort'),
            'fields' => $fields,
        ];
    }

    private function target(ServerRequestInterface $request): FieldGroup
    {
        return $this->groups->find($this->page->parameter($request, 'key')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?FieldGroup $group, array $values, array $errors = [], int $status = 200, string $focus = '', bool $unsaved = false): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $types = [];
        foreach ($this->types->all() as $type) {
            $types[] = ['value' => $type->key, 'label' => $type->plural($locale), 'code' => $type->key];
        }
        $fieldTypes = [];
        foreach ($this->fieldTypes->all() as $name => $fieldType) {
            $fieldTypes[] = ['value' => $name, 'label' => $this->translator->translate($fieldType->label(), [], $locale)];
        }
        $heading = $group === null
            ? $this->translator->translate('schema.group.new', [], $locale)
            : $this->translator->translate('schema.group.edit', ['name' => $group->name($locale)], $locale);

        return $this->page->render($request, 'admin/schema/field_group_form.html.twig', [
            'heading' => $heading,
            'tab' => 'field_groups',
            'group' => $group,
            'values' => $values,
            'errors' => $errors,
            'type_options' => $types,
            'field_types' => $fieldTypes,
            'focus' => $focus,
            'unsaved' => $unsaved,
            'text_languages' => $this->translator->available(),
            'breadcrumbs' => [
                ['label' => $this->translator->translate('schema.title', [], $locale), 'path' => '/admin/schema/field-groups'],
                ['label' => $heading, 'path' => ''],
            ],
        ], $status);
    }
}
