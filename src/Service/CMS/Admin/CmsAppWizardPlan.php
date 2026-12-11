<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\CmsApp;
use App\Entity\Language;
use App\Entity\Section;
use App\Exception\ServiceException;
use App\Repository\CmsAppRepository;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Routing\RouteConflictValidator;
use App\Service\CMS\DataQuery\DataQueryEngine;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Text\TextKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plans the pages, fields and columns of a CMS-app wizard scaffold (task 2026-12-08-architecture-cleanup part 9).
 */
class CmsAppWizardPlan extends BaseService
{

    private const FORM_FIELD_STYLES = [
        'text-input',
        'textarea',
        'select',
        'checkbox',
        'radio',
        'number-input',
        'image',
        'files',
        'file-input',
    ];




    public const MAX_LIST_COLUMNS = 30;



    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly DataService $dataService,
        private readonly DataQueryEngine $queryEngine,
        private readonly FormFieldKeyResolver $keyResolver,
        private readonly RouteConflictValidator $conflictValidator,
        private readonly TranslationResolver $translations,
    ) {
    }

    /**
     * Resolve the numeric `data_tables.id` for a table name (a list binds its
     * table by id).
     */
    public function resolveDataTableId(string $dataTableName): int
    {
        $dataTable = $this->dataService->getDataTableByName($dataTableName);
        if ($dataTable === null) {
            throw ServiceException::withText(
                'cms_app_table_unresolved',
                sprintf('CMS app creation failed: data table "%s" could not be resolved for the list.', $dataTableName),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        return (int) $dataTable->getId();
    }

    /**
     * @return array{keyword: string, url: string, surface: string, role: string, is_detail: bool, path_pattern: string, requirements: array<string, string>|null}
     */
    public function pagePlan(string $keyword, string $url, string $surface, string $role, bool $isDetail, string $recordParam): array
    {
        return [
            'keyword' => $keyword,
            'url' => $url,
            'surface' => $surface,
            'role' => $role,
            'is_detail' => $isDetail,
            'path_pattern' => $url,
            'requirements' => $isDetail ? [$recordParam => '\\d+'] : null,
        ];
    }

    /**
     * Reject the wizard if any intended keyword already exists or the intended
     * active route set conflicts with existing routes or itself.
     *
     * @param list<array{keyword: string, url: string, surface: string, role: string, is_detail: bool, path_pattern: string, requirements: array<string, string>|null}> $plan
     */
    public function assertNoConflicts(array $plan): void
    {
        foreach ($plan as $entry) {
            if ($this->pageRepository->findOneBy(['keyword' => $entry['keyword']]) !== null) {
                $this->throwConflict(sprintf('A page with keyword "%s" already exists.', $entry['keyword']));
            }
            if ($this->pageRepository->findOneBy(['url' => $entry['url']]) !== null) {
                $this->throwConflict(sprintf('A page with url "%s" already exists.', $entry['url']));
            }
        }

        $patterns = [];
        foreach ($plan as $entry) {
            $patterns[] = ['path_pattern' => $entry['path_pattern']];
        }

        $conflicts = $this->conflictValidator->findConflictsForSet($patterns, null);
        if ($conflicts !== []) {
            $messages = [];
            foreach ($conflicts as $conflict) {
                $messages[] = $conflict['message'];
            }
            $this->throwConflict('Route conflict: ' . implode('; ', $messages));
        }
    }

    /**
     * The locale the scaffold writes its texts in: the CMS default language. The scaffold writes each text once, in
     * that language; the other languages are filled in on the Translations screen.
     *
     * @return list<string>
     */
    public function resolveContentLocales(): array
    {
        $language = $this->entityManager->getRepository(Language::class)->find($this->translations->effectiveDefaultLanguageId());
        $locale = $language?->getLocale();
        if ($locale === null || $locale === '') {
            throw ServiceException::withText('default_language_without_locale', 'CMS app creation failed: the CMS default language has no locale.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return [$locale];
    }

    /**
     * Normalize the requested form fields into a validated list of
     * {name, style, label, kind?}. No `form_fields` is an empty list: the caller
     * decides whether a form needs fields. Styles `image` and `files` scaffold a
     * `file-input` with the right accept / multiple / files_public flags.
     *
     * @param mixed $raw
     * @return list<array{name: string, style: string, label: string, translatable: bool, kind?: string}>
     */
    public function parseFormFields(mixed $raw): array
    {
        $fields = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (!is_array($entry)) {
                    $this->throwBadRequest('Each form field must be an object with a name and style.');
                }
                $name = strtolower(trim($this->asString($entry['name'] ?? '')));
                if (!preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                    $this->throwBadRequest(sprintf('Form field name "%s" must be a snake_case identifier.', $name));
                }
                $style = $this->asString($entry['style'] ?? 'text-input') ?: 'text-input';
                if (!in_array($style, self::FORM_FIELD_STYLES, true)) {
                    $this->throwBadRequest(sprintf('Form field style "%s" is not supported.', $style));
                }
                $label = $this->asString($entry['label'] ?? '') ?: ucfirst(str_replace('_', ' ', $name));
                $translatable = ($entry['translatable'] ?? false) === true;
                if ($translatable && !in_array($style, ['text-input', 'textarea'], true)) {
                    $this->throwBadRequest(sprintf(
                        'Form field "%s" of type "%s" cannot be translatable.',
                        $name,
                        $style
                    ));
                }
                $kind = match ($style) {
                    'image' => 'image',
                    'files' => 'files',
                    default => null,
                };
                $field = [
                    'name' => $name,
                    'style' => in_array($style, ['image', 'files'], true) ? 'file-input' : $style,
                    'label' => $label,
                    'translatable' => $translatable,
                ];
                if ($kind !== null) {
                    $field['kind'] = $kind;
                }
                $fields[] = $field;
            }
        }

        $names = array_column($fields, 'name');
        if (count($names) !== count(array_unique($names))) {
            $this->throwBadRequest('Form field names must be unique.');
        }
        if (count($fields) > self::MAX_LIST_COLUMNS) {
            $this->throwBadRequest(sprintf('A list shows at most %d fields.', self::MAX_LIST_COLUMNS));
        }

        return $fields;
    }

    /**
     * The URL namespace of the lists of an app: the base name as a list key
     * (`^[a-z][a-z0-9_]{0,31}$`).
     */
    public function listKeyFromBaseName(string $baseName): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', $baseName), '_');
        if ($key === '' || !ctype_alpha($key[0])) {
            $key = 'l_' . $key;
        }

        return substr($key, 0, 32);
    }

    /**
     * The columns of a list that shows the fields of the scaffolded form: one
     * per input, named by the input (the import turns the names into the keys of
     * the new inputs), in the order of the form.
     *
     * @param list<array{name: string, style: string, label: string, kind?: string}> $formFields
     * @return list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}>
     */
    public function formColumns(array $formFields): array
    {
        $columns = [];
        foreach ($formFields as $field) {
            $kind = $field['kind'] ?? null;
            $format = match (true) {
                $kind === 'image' || ($field['style'] === 'file-input' && $kind !== 'files') => 'image',
                $kind === 'files' || $field['style'] === 'file-input' => 'file',
                ($field['kind'] ?? null) === 'status' => 'badge',
                $field['style'] === 'number-input' => 'number',
                $field['style'] === 'checkbox' => 'boolean',
                $field['name'] === 'status' && $field['style'] === 'select' => 'badge',
                default => null,
            };
            $columns[] = [
                'field' => $field['name'],
                'label' => $field['label'],
                'sortable' => !in_array($field['style'], ['file-input'], true),
                'searchable' => in_array($field['style'], ['text-input', 'textarea'], true),
                'format' => $format,
                'choice' => in_array($field['style'], ['select', 'radio'], true),
            ];
        }

        return $columns;
    }

    /**
     * The columns of a list over an existing table: every stored column, named by
     * its key; the input name is the label when the table belongs to a form.
     *
     * @return list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}>
     */
    public function tableColumns(string $dataTableName): array
    {
        $table = $this->dataService->getDataTableByName($dataTableName);
        if ($table === null) {
            return [];
        }

        $names = ctype_digit($dataTableName) ? $this->keyResolver->getFieldKeyToName($dataTableName) : [];
        $columns = [];
        foreach ($this->queryEngine->columnsOf((int) $table->getId()) as $key => $column) {
            $columns[] = [
                'field' => $key,
                'label' => $names[$key] ?? $key,
                'sortable' => true,
                'searchable' => $column['type'] === LookupService::DATA_COL_VALUE_TYPES_TEXT,
                'format' => match ($column['type']) {
                    LookupService::DATA_COL_VALUE_TYPES_NUMBER => 'number',
                    LookupService::DATA_COL_VALUE_TYPES_DATE => 'date',
                    LookupService::DATA_COL_VALUE_TYPES_DATETIME => 'datetime',
                    LookupService::DATA_COL_VALUE_TYPES_BOOLEAN => 'boolean',
                    default => null,
                },
                'choice' => false,
            ];
            if (count($columns) >= self::MAX_LIST_COLUMNS) {
                break;
            }
        }

        return $columns;
    }

    /**
     * The fields of the detail page over an existing table: one text field per
     * stored column, named like the list columns (the input name when the table
     * belongs to a form, else the key).
     *
     * @return list<array{name: string, style: string, label: string, translatable: bool}>
     */
    public function tableFields(string $dataTableName): array
    {
        return array_map(
            static fn (array $column): array => [
                'name' => $column['label'],
                'style' => 'text-input',
                'label' => $column['label'],
                'translatable' => false,
            ],
            $this->tableColumns($dataTableName),
        );
    }

    /**
     * The `list_columns` document of a list over these columns. The label of a column is a text of the list, not part
     * of the document ({@see self::columnTexts()}).
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     */
    public function columnsJson(array $columns, int $limit): string
    {
        $items = [];
        foreach (array_slice($columns, 0, $limit) as $column) {
            $item = ['field' => $column['field']];
            if ($column['sortable']) {
                $item['sortable'] = true;
            }
            if ($column['searchable']) {
                $item['searchable'] = true;
            }
            if ($column['format'] !== null) {
                $item['format'] = $column['format'];
            }
            $items[] = $item;
        }

        return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    /**
     * The labels of the columns of a list as the texts of the list: `list_columns.<column>` => locale => label.
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     * @param list<string> $contentLocales
     * @return array<string, array<string, string>>
     */
    public function columnTexts(array $columns, int $limit, array $contentLocales): array
    {
        $texts = [];
        foreach (array_slice($columns, 0, $limit) as $column) {
            $texts[TextKey::item('list_columns', $column['field'])] = $this->texts($column['label'], $contentLocales);
        }

        return $texts;
    }

    /**
     * The label of the visitor control of a list ({@see self::controlsJson()}) as a text of the list:
     * `list_controls.<id>` => locale => label.
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     * @param list<string> $contentLocales
     * @return array<string, array<string, string>>
     */
    public function controlTexts(array $columns, int $limit, array $contentLocales): array
    {
        foreach (array_slice($columns, 0, $limit) as $column) {
            if ($column['choice']) {
                return [TextKey::item('list_controls', substr($column['field'], 0, 32)) => $this->texts($column['label'], $contentLocales)];
            }
        }

        return [];
    }

    /**
     * The visitor controls of a list: a choice of the values of the first
     * select or radio input, counted inside the visitor's dataset.
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     */
    public function controlsJson(array $columns, int $limit): string
    {
        foreach (array_slice($columns, 0, $limit) as $column) {
            if ($column['choice']) {
                return json_encode([[
                    'id' => substr($column['field'], 0, 32),
                    'type' => 'select',
                    'field' => $column['field'],
                    'options_from' => 'data',
                ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
            }
        }

        return '[]';
    }

    /**
     * One editable interpolation line listing every field token (e.g.
     * "{{team_member.name}} {{team_member.email}}"). Row data is exposed under
     * the configured entry scope so templates stay explicit and searchable.
     *
     * @param list<array{name: string, style: string, label: string}> $formFields
     */
    public function fieldInterpolationBlock(array $formFields, string $scope): string
    {
        return implode(' ', array_map(
            static fn (array $field): string => '{{' . $scope . '.' . $field['name'] . '}}',
            $formFields,
        ));
    }

    /**
     * Derive a snake_case entry scope from the app base slug (e.g. team-members → team_member).
     */
    public function entryScopeFromBaseName(string $baseName): string
    {
        $parts = explode('-', $baseName);
        $last = (string) array_pop($parts);
        if ($last === '') {
            $last = $baseName;
        }
        if (str_ends_with($last, 'ies') && strlen($last) > 3) {
            $last = substr($last, 0, -3) . 'y';
        } elseif (str_ends_with($last, 's') && strlen($last) > 1 && !str_ends_with($last, 'ss')) {
            $last = substr($last, 0, -1);
        }
        $parts[] = $last;

        return implode('_', $parts);
    }

    public function entryRecordRouteParam(string $recordParam): string
    {
        return $recordParam !== '' ? $recordParam : 'record_id';
    }

    /**
     * The text of a translatable field: the same value in every given locale (the scaffold gives one, the CMS default).
     *
     * @param list<string> $contentLocales
     * @return array<string, string> locale => text
     */
    public function texts(string $value, array $contentLocales): array
    {
        $texts = [];
        foreach ($contentLocales as $locale) {
            $texts[$locale] = $value;
        }

        return $texts;
    }
    /**
     * @param mixed $value
     * @return list<int>
     */
    public function intList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $result[] = (int) $item;
            }
        }

        return $result;
    }

}
