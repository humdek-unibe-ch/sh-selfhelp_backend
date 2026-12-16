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
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Text\TextKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds the section trees of a CMS-app wizard scaffold (task 2026-12-08-architecture-cleanup part 9).
 */
class CmsAppWizardSections extends BaseService
{
    private const STATUS_FILTER = '{"mode":"and","children":[{"column":"status","operator":"eq","value":"published"}]}';

    private const STATUS_QUICK_ACTIONS = '['
        . '{"id":"publish","set":{"status":"published"},'
        . '"when":{"mode":"and","children":[{"column":"status","operator":"eq","value":"draft"}]}},'
        . '{"id":"unpublish","set":{"status":"draft"},'
        . '"when":{"mode":"and","children":[{"column":"status","operator":"eq","value":"published"}]}}'
        . ']';

    private const IMAGE_ACCEPT = 'image/jpeg,image/png,image/webp,image/gif';

    private const MAX_PUBLIC_COLUMNS = 6;

    private const PUBLIC_PAGE_SIZE = 12;

    public function __construct(
        private readonly CmsAppWizardPlan $plan,
    ) {
    }

    /**
     * The CMS surface: ONE `entry-form-list` that is also the form. It shows
     * every record, adds, edits and deletes them in a dialog, offers history,
     * and holds the inputs as its children. Without a form (an existing table)
     * the list reads the table by id and can only delete and run quick actions.
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     * @param list<array{name: string, style: string, label: string, kind?: string}> $formFields
     * @param list<string> $contentLocales the locales the texts are written in
     * @return list<array<string, mixed>>
     */
    public function buildCmsListSections(
        string $baseName,
        string $listTitle,
        array $columns,
        array $formFields,
        ?int $dataTableId,
        bool $withForm,
        bool $withStatus,
        array $contentLocales
    ): array {
        $properties = [
            'list_key' => $this->plan->listKeyFromBaseName($baseName),
            'list_layout' => 'table',
            'form_presentation' => 'modal',
            'page_size' => '25',
            'list_columns' => $this->plan->columnsJson($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS),
            'list_controls' => $this->plan->controlsJson($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS),
            // An editorial list shows every record to the people who may open the page.
            'own_entries_only' => '0',
            'allow_create' => $withForm ? '1' : '0',
            'allow_update' => $withForm ? '1' : '0',
            'allow_delete' => '1',
            'show_history' => $withForm ? '1' : '0',
        ];
        $texts = ['title' => $this->plan->texts($listTitle, $contentLocales)]
            + $this->plan->columnTexts($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS, $contentLocales)
            + $this->plan->controlTexts($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS, $contentLocales);
        if ($withForm) {
            $texts['alert_success'] = $this->plan->texts('Saved.', $contentLocales);
        }
        if ($withStatus && $withForm) {
            $properties['quick_actions'] = self::STATUS_QUICK_ACTIONS;
            // The labels of the two quick actions are texts of their items
            $texts[TextKey::item('quick_actions', 'publish')] = $this->plan->texts('Publish', $contentLocales);
            $texts[TextKey::item('quick_actions', 'unpublish')] = $this->plan->texts('Unpublish', $contentLocales);
        }
        if ($dataTableId !== null) {
            $properties['data_table'] = (string) $dataTableId;
        }

        $section = [
            'section_name' => $baseName . '-cms-list',
            'style_name' => 'entry-form-list',
            'properties' => $properties,
            'texts' => $texts,
        ];
        if ($withForm) {
            $section['children'] = $this->buildListInputChildren($baseName, $formFields, $contentLocales);
        }

        return [$section];
    }

    /**
     * The inputs of the list-as-form: one child section per field.
     *
     * @param list<array{name: string, style: string, label: string, translatable?: bool, kind?: string}> $formFields
     * @param list<string> $contentLocales the locales the texts are written in
     * @return list<array<string, mixed>>
     */
    public function buildListInputChildren(string $baseName, array $formFields, array $contentLocales): array
    {
        $inputChildren = [];
        foreach ($formFields as $field) {
            $properties = ['name' => $field['name']];
            $texts = ['label' => $this->plan->texts($field['label'], $contentLocales)];
            if (($field['translatable'] ?? false) === true) {
                $properties['translatable'] = '1';
            }
            $kind = $field['kind'] ?? null;
            if ($field['style'] === 'select' && ($kind === 'status' || $field['name'] === 'status')) {
                // The options are a list of values; the text of each option is a text of the select, under its value
                $properties['options'] = '[{"value":"draft","sort":1},{"value":"published","sort":2}]';
                $texts[TextKey::item('options', 'draft')] = $this->plan->texts('Draft', $contentLocales);
                $texts[TextKey::item('options', 'published')] = $this->plan->texts('Published', $contentLocales);
                $properties['value'] = 'draft';
            }
            if ($field['style'] === 'file-input') {
                $properties['files_public'] = '1';
                if ($kind === 'image' || $kind === null) {
                    $properties['web_file_input_accept'] = self::IMAGE_ACCEPT;
                }
                if ($kind === 'files') {
                    $properties['web_file_input_multiple'] = '1';
                }
            }
            $inputChildren[] = [
                'section_name' => $baseName . '-form-' . $field['name'],
                'style_name' => $field['style'],
                'properties' => $properties,
                'texts' => $texts,
            ];
        }

        return $inputChildren;
    }
    /**
     * The public list: a read-only `data-view` of the table as cards, with a
     * "Open" link to the public detail page on every row. The detail is a
     * normal, shareable full page (NOT a modal), so the public URL stays
     * linkable. Nothing here can write: a data view refuses every write.
     *
     * @param list<array{field: string, label: string, sortable: bool, searchable: bool, format: string|null, choice: bool}> $columns
     * @param list<string> $contentLocales
     * @return list<array<string, mixed>>
     */
    public function buildPublicListSections(
        string $baseName,
        string $dataTableName,
        string $listTitle,
        array $columns,
        bool $withStatus,
        array $contentLocales
    ): array {
        $dataTableId = $this->plan->resolveDataTableId($dataTableName);
        $viewProperties = [
            'list_key' => $this->plan->listKeyFromBaseName($baseName),
            'data_table' => (string) $dataTableId,
            'list_layout' => 'cards',
            'page_size' => (string) self::PUBLIC_PAGE_SIZE,
            'list_columns' => $this->plan->columnsJson($columns, self::MAX_PUBLIC_COLUMNS),
            'list_controls' => $this->plan->controlsJson($columns, self::MAX_PUBLIC_COLUMNS),
            'own_entries_only' => '0',
            'detail_url' => '/' . $baseName . '/{record_id}',
        ];
        if ($withStatus) {
            $viewProperties['list_fixed_filter'] = self::STATUS_FILTER;
        }

        return [[
            'section_name' => $baseName . '-page',
            'style_name' => 'container',
            'properties' => [
                'size' => 'lg',
                'spacing' => '{"pt":"xl","pb":"xl","ps":"md","pe":"md"}',
            ],
            'children' => [[
                'section_name' => $baseName . '-view',
                'style_name' => 'data-view',
                'properties' => $viewProperties,
                'texts' => ['title' => $this->plan->texts($listTitle, $contentLocales)]
                    + $this->plan->columnTexts($columns, self::MAX_PUBLIC_COLUMNS, $contentLocales)
                    + $this->plan->controlTexts($columns, self::MAX_PUBLIC_COLUMNS, $contentLocales),
            ]],
        ]];
    }
    /**
     * @param list<array{name: string, style: string, label: string, translatable?: bool, kind?: string}> $formFields
     * @param list<string> $contentLocales
     * @return list<array<string, mixed>>
     */
    public function buildDetailSections(
        string $baseName,
        string $dataTableName,
        string $recordParam,
        string $detailTitle,
        array $formFields,
        bool $withStatus,
        array $contentLocales
    ): array {
        $dataTableId = $this->plan->resolveDataTableId($dataTableName);
        $recordProperties = [
            'view_mode' => 'record',
            'load_record_from' => $this->plan->entryRecordRouteParam($recordParam),
            'data_table' => (string) $dataTableId,
            'own_entries_only' => '0',
            'list_layout' => 'custom',
            'list_columns' => $this->detailColumnsJson($formFields),
        ];
        // F166: typed list_fixed_filter bounds the public detail (and its files).
        if ($withStatus) {
            $recordProperties['list_fixed_filter'] = self::STATUS_FILTER;
        }

        $children = [
            [
                'section_name' => $baseName . '-detail-title',
                'style_name' => 'title',
                'texts' => [
                    'content' => $this->plan->texts($detailTitle, $contentLocales),
                ],
            ],
        ];
        $imageField = null;
        $filesField = null;
        $textFields = [];
        foreach ($formFields as $field) {
            $kind = $field['kind'] ?? null;
            if ($kind === 'image' || ($field['style'] === 'file-input' && $kind !== 'files' && $imageField === null)) {
                $imageField = $field;
                continue;
            }
            if ($kind === 'files') {
                $filesField = $field;
                continue;
            }
            if ($field['name'] === 'status') {
                continue;
            }
            $textFields[] = $field;
        }
        if ($imageField !== null) {
            $children[] = [
                'section_name' => $baseName . '-detail-image',
                'style_name' => 'image',
                'texts' => [
                    'img_src' => $this->plan->texts('{{' . $imageField['name'] . '__url}}', $contentLocales),
                    'alt' => $this->plan->texts($imageField['label'], $contentLocales),
                ],
            ];
        }
        $children[] = [
            'section_name' => $baseName . '-detail-fields',
            'style_name' => 'text',
            'texts' => [
                'text' => $this->plan->texts($this->plan->fieldInterpolationBlock($textFields !== [] ? $textFields : $formFields), $contentLocales),
            ],
        ];
        if ($filesField !== null) {
            // `__links` is server-built HTML (`<a href>` list) for the existing
            // `text` style on web and mobile; `__files` stays for authors who need JSON.
            $children[] = [
                'section_name' => $baseName . '-detail-downloads',
                'style_name' => 'text',
                'texts' => [
                    'text' => $this->plan->texts('{{' . $filesField['name'] . '__links}}', $contentLocales),
                ],
            ];
        }

        return [[
            'section_name' => $baseName . '-detail',
            'style_name' => 'data-view',
            'properties' => $recordProperties,
            'texts' => $this->detailColumnTexts($formFields, $contentLocales),
            'children' => $children,
        ]];
    }

    /**
     * Every form field as a list column so one-record templates can resolve tokens.
     *
     * @param list<array{name: string, style: string, label: string, kind?: string}> $formFields
     */
    private function detailColumnsJson(array $formFields): string
    {
        $items = [];
        foreach ($formFields as $field) {
            $item = ['field' => $field['name']];
            $kind = $field['kind'] ?? null;
            if ($kind === 'image' || ($field['style'] === 'file-input' && $kind !== 'files')) {
                $item['format'] = 'image';
            } elseif ($kind === 'files' || $field['style'] === 'file-input') {
                $item['format'] = 'file';
            } elseif ($field['name'] === 'status' || ($field['style'] === 'select' || $field['style'] === 'radio')) {
                $item['format'] = 'badge';
            }
            $items[] = $item;
        }

        return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    /**
     * @param list<array{name: string, style: string, label: string, kind?: string}> $formFields
     * @param list<string> $contentLocales
     * @return array<string, array<string, string>>
     */
    private function detailColumnTexts(array $formFields, array $contentLocales): array
    {
        $texts = [];
        foreach ($formFields as $field) {
            $texts[TextKey::item('list_columns', $field['name'])] = $this->plan->texts($field['label'], $contentLocales);
        }

        return $texts;
    }

}
