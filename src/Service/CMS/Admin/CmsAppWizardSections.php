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
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds the section trees of a CMS-app wizard scaffold (task 2026-12-08-architecture-cleanup part 9).
 */
class CmsAppWizardSections extends BaseService
{
    private const STATUS_FILTER = '{"mode":"and","children":[{"column":"status","operator":"eq","value":"published"}]}';

    private const STATUS_QUICK_ACTIONS = '['
        . '{"id":"publish","label":"Publish","set":{"status":"published"},'
        . '"when":{"mode":"and","children":[{"column":"status","operator":"eq","value":"draft"}]}},'
        . '{"id":"unpublish","label":"Unpublish","set":{"status":"draft"},'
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
     * @param list<string> $contentLocales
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
        array $contentLocales,
        string $propertyLocale
    ): array {
        $fields = [
            'title' => $this->plan->contentField($listTitle, $contentLocales),
            'list_key' => $this->plan->propertyField($this->plan->listKeyFromBaseName($baseName), $propertyLocale),
            'list_layout' => $this->plan->propertyField('table', $propertyLocale),
            'form_presentation' => $this->plan->propertyField('modal', $propertyLocale),
            'page_size' => $this->plan->propertyField('25', $propertyLocale),
            'list_columns' => $this->plan->propertyField($this->plan->columnsJson($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS), $propertyLocale),
            'list_controls' => $this->plan->propertyField($this->plan->controlsJson($columns, CmsAppWizardPlan::MAX_LIST_COLUMNS), $propertyLocale),
            // An editorial list shows every record to the people who may open the page.
            'own_entries_only' => $this->plan->propertyField('0', $propertyLocale),
            'allow_create' => $this->plan->propertyField($withForm ? '1' : '0', $propertyLocale),
            'allow_update' => $this->plan->propertyField($withForm ? '1' : '0', $propertyLocale),
            'allow_delete' => $this->plan->propertyField('1', $propertyLocale),
            'show_history' => $this->plan->propertyField($withForm ? '1' : '0', $propertyLocale),
        ];
        if ($withForm) {
            $fields['alert_success'] = $this->plan->contentField('Saved.', $contentLocales);
        }
        if ($withStatus && $withForm) {
            $fields['quick_actions'] = $this->plan->propertyField(self::STATUS_QUICK_ACTIONS, $propertyLocale);
        }
        if ($dataTableId !== null) {
            $fields['data_table'] = $this->plan->propertyField((string) $dataTableId, $propertyLocale);
        }

        $section = [
            'section_name' => $baseName . '-cms-list',
            'style_name' => 'entry-form-list',
            'fields' => $fields,
        ];
        if ($withForm) {
            $section['children'] = $this->buildListInputChildren($baseName, $formFields, $contentLocales, $propertyLocale);
        }

        return [$section];
    }

    /**
     * The inputs of the list-as-form: one child section per field.
     *
     * @param list<array{name: string, style: string, label: string, translatable?: bool, kind?: string}> $formFields
     * @param list<string> $contentLocales
     * @return list<array<string, mixed>>
     */
    public function buildListInputChildren(string $baseName, array $formFields, array $contentLocales, string $propertyLocale): array
    {
        $inputChildren = [];
        foreach ($formFields as $field) {
            $fields = [
                'name' => $this->plan->propertyField($field['name'], $propertyLocale),
                'label' => $this->plan->contentField($field['label'], $contentLocales),
            ];
            if (($field['translatable'] ?? false) === true) {
                $fields['translatable'] = $this->plan->propertyField('1', $propertyLocale);
            }
            $kind = $field['kind'] ?? null;
            if ($field['style'] === 'select' && ($kind === 'status' || $field['name'] === 'status')) {
                $fields['options'] = $this->plan->propertyField(
                    '[{"value":"draft","sort":1},{"value":"published","sort":2}]',
                    $propertyLocale
                );
                $fields['option_labels'] = $this->plan->contentField(
                    '{"draft":"Draft","published":"Published"}',
                    $contentLocales
                );
                $fields['value'] = $this->plan->propertyField('draft', $propertyLocale);
            }
            if ($field['style'] === 'file-input') {
                $fields['files_public'] = $this->plan->propertyField('1', $propertyLocale);
                if ($kind === 'image' || $kind === null) {
                    $fields['web_file_input_accept'] = $this->plan->propertyField(self::IMAGE_ACCEPT, $propertyLocale);
                }
                if ($kind === 'files') {
                    $fields['web_file_input_multiple'] = $this->plan->propertyField('1', $propertyLocale);
                }
            }
            $inputChildren[] = [
                'section_name' => $baseName . '-form-' . $field['name'],
                'style_name' => $field['style'],
                'fields' => $fields,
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
        array $contentLocales,
        string $propertyLocale
    ): array {
        $dataTableId = $this->plan->resolveDataTableId($dataTableName);
        $viewFields = [
            'title' => $this->plan->contentField($listTitle, $contentLocales),
            'list_key' => $this->plan->propertyField($this->plan->listKeyFromBaseName($baseName), $propertyLocale),
            'data_table' => $this->plan->propertyField((string) $dataTableId, $propertyLocale),
            'list_layout' => $this->plan->propertyField('cards', $propertyLocale),
            'page_size' => $this->plan->propertyField((string) self::PUBLIC_PAGE_SIZE, $propertyLocale),
            'list_columns' => $this->plan->propertyField($this->plan->columnsJson($columns, self::MAX_PUBLIC_COLUMNS), $propertyLocale),
            'list_controls' => $this->plan->propertyField($this->plan->controlsJson($columns, self::MAX_PUBLIC_COLUMNS), $propertyLocale),
            'own_entries_only' => $this->plan->propertyField('0', $propertyLocale),
            'detail_url' => $this->plan->propertyField('/' . $baseName . '/{record_id}', $propertyLocale),
        ];
        if ($withStatus) {
            $viewFields['list_fixed_filter'] = $this->plan->propertyField(self::STATUS_FILTER, $propertyLocale);
        }

        return [[
            'section_name' => $baseName . '-page',
            'style_name' => 'container',
            'fields' => [
                'size' => $this->plan->propertyField('lg', $propertyLocale),
                'spacing' => $this->plan->propertyField('{"pt":"xl","pb":"xl","ps":"md","pe":"md"}', $propertyLocale),
            ],
            'children' => [[
                'section_name' => $baseName . '-view',
                'style_name' => 'data-view',
                'fields' => $viewFields,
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
        array $contentLocales,
        string $propertyLocale
    ): array {
        $dataTableId = $this->plan->resolveDataTableId($dataTableName);
        $scope = $this->plan->entryScopeFromBaseName($baseName);
        $recordFields = [
            'data_table' => $this->plan->propertyField((string) $dataTableId, $propertyLocale),
            'own_entries_only' => $this->plan->propertyField('0', $propertyLocale),
            'load_record_from' => $this->plan->propertyField($this->plan->entryRecordRouteParam($recordParam), $propertyLocale),
            'scope' => $this->plan->propertyField($scope, $propertyLocale),
        ];
        // F166: typed fixed_filter bounds the public detail (and its files).
        if ($withStatus) {
            $recordFields['fixed_filter'] = $this->plan->propertyField(self::STATUS_FILTER, $propertyLocale);
        }

        $children = [
            [
                'section_name' => $baseName . '-detail-title',
                'style_name' => 'title',
                'fields' => [
                    'content' => $this->plan->contentField($detailTitle, $contentLocales),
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
                'fields' => [
                    'img_src' => $this->plan->contentField('{{' . $scope . '.' . $imageField['name'] . '__url}}', $contentLocales),
                    'alt' => $this->plan->contentField($imageField['label'], $contentLocales),
                ],
            ];
        }
        $children[] = [
            'section_name' => $baseName . '-detail-fields',
            'style_name' => 'text',
            'fields' => [
                'text' => $this->plan->contentField($this->plan->fieldInterpolationBlock($textFields !== [] ? $textFields : $formFields, $scope), $contentLocales),
            ],
        ];
        if ($filesField !== null) {
            // `__links` is server-built HTML (`<a href>` list) for the existing
            // `text` style on web and mobile; `__files` stays for authors who need JSON.
            $children[] = [
                'section_name' => $baseName . '-detail-downloads',
                'style_name' => 'text',
                'fields' => [
                    'text' => $this->plan->contentField('{{' . $scope . '.' . $filesField['name'] . '__links}}', $contentLocales),
                ],
            ];
        }

        return [[
            'section_name' => $baseName . '-detail',
            'style_name' => 'entry-record',
            'fields' => $recordFields,
            'children' => $children,
        ]];
    }

}
