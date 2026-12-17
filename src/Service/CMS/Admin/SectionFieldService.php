<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Entity\Field;
use App\Entity\Group;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\Section;
use App\Entity\StylesField;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\CMS\Admin\Traits\FieldValidatorTrait;
use App\Service\CMS\DataColumnService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\DataQuery\DataConfigValidator;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Admin\AdminAssetService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\PropertyStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Service for handling section field operations
 */
class SectionFieldService extends BaseService
{
    use FieldValidatorTrait;

    /**
     * Field types whose option list is read from the database when the field is
     * drawn: groups, data tables, page keywords, and the assets the CALLER may
     * manage. These lists change on their own and (for assets) differ per
     * caller, so they are never part of the cached section payload; see
     * {@see withPickerOptions()}.
     */
    private const PICKER_FIELD_TYPES = ['select-group', 'select-data_table', 'select-page-keyword', 'select-image', 'select-video'];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableService $dataTableService,
        private readonly DataColumnService $dataColumnService,
        private readonly CacheService $cache,
        private readonly AdminAssetService $adminAssetService,
        private readonly SectionRepository $sectionRepository,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly AssetAccessService $assetAccessService,
        private readonly SectionTableBindingGuard $tableBindingGuard,
        private readonly DataConfigValidator $dataConfigValidator,
        private readonly FormListConfigValidator $listConfigValidator,
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly FieldValueStore $fieldValues,
        private readonly StructureTexts $structures,
    ) {
    }

    /**
     * Cache key of one section's fields. Every place that invalidates it uses
     * this method. The `v3` marks the payload of the text store: `translatable`
     * on each field, a text field's `translations`, a property's `value`, the
     * `item_texts` of a structured property; no picker option lists.
     */
    public static function fieldsCacheKey(int $sectionId): string
    {
        return "section_fields_v3_{$sectionId}";
    }

    /**
     * Get section fields with translations.
     *
     * The result is cached and the same for every caller, so a field whose
     * options are read from the database (a picker with no config of its own)
     * has `config: null` here. Add its options with {@see withPickerOptions()}
     * after every cache read, whether this one or a cache that holds this
     * result.
     *
     * @param Section $section The section entity
     * @return list<array<string, mixed>> The formatted fields with translations
     */
    public function getSectionFields(Section $section): array
    {
        return $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->withEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $section->getId())
            ->getItem(
                self::fieldsCacheKey((int) $section->getId()),
                function () use ($section) {
                    return $this->fetchSectionFieldsFromDatabase($section);
                }
            );
    }

    /**
     * Fill in the option lists of the pickers in fields read from a cache.
     *
     * A picker whose config is `null` takes its options from the database now:
     * groups, data tables and page keywords from their own caches (so a new
     * group shows at once), and the assets the CALLER may manage (an editor
     * with a narrower grant must not see, or be served, another editor's list).
     * A field that carries its own config in the database keeps it.
     *
     * @param array<mixed> $fields fields as returned by {@see getSectionFields()}
     * @return list<array<string, mixed>>
     */
    public function withPickerOptions(array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            $field = $this->asAssocArray($field);
            if (array_key_exists('config', $field) && $field['config'] === null) {
                $field['config'] = $this->getFieldConfig($this->asString($field['type'] ?? ''));
            }
            $result[] = $field;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchSectionFieldsFromDatabase(Section $section): array
    {

        // Get style and its fields
        $style = $section->getStyle();
        if (!$style) {
            return [];
        }

        // Get all StylesField for this style ordered by priority asc and field name asc
        $stylesFields = $style->getStylesFields()?->toArray() ?? [];
        usort($stylesFields, function (StylesField $a, StylesField $b): int {
            $priorityA = $a->getField()?->getType()?->getPosition() ?? PHP_INT_MAX;
            $priorityB = $b->getField()?->getType()?->getPosition() ?? PHP_INT_MAX;
            if ($priorityA !== $priorityB) {
                return $priorityA - $priorityB;
            }
            return strcasecmp($this->asString($a->getField()?->getName()), $this->asString($b->getField()?->getName()));
        });

        // The texts and the properties of this section: one read of each store
        $sectionId = (int) $section->getId();
        $texts = $this->texts->all(TextStore::OWNER_SECTION, [$sectionId])[$sectionId] ?? [];
        $properties = $this->properties->ofSections([$sectionId])[$sectionId] ?? [];
        $localeOf = [];
        /** @var list<Language> $liveLanguages */
        $liveLanguages = $this->entityManager->getRepository(Language::class)->findLiveLanguages();
        foreach ($liveLanguages as $language) {
            $localeOf[(int) $language->getId()] = (string) $language->getLocale();
        }

        // Format fields with their texts or their value
        $formattedFields = [];
        foreach ($stylesFields as $stylesField) {
            $field = $stylesField->getField();
            if (!$field)
                continue;

            $fieldId = (int) $field->getId();
            $fieldName = $this->asString($field->getName());
            $fieldTypeName = $field->getType()?->getName();

            $fieldData = [
                'id' => $fieldId,
                'name' => $field->getName(),
                // Single backend source of truth for field scope (mobile rendering
                // plan, section 6.4). The CMS section inspector groups by this value
                // and must not re-derive it from the field name or the translatable flag.
                'scope' => StyleRepository::deriveFieldScope($fieldName, $field->isTranslatable()),
                'title' => $stylesField->getTitle(),
                'type' => $fieldTypeName,
                'default_value' => $stylesField->getDefaultValue(),
                'help' => $stylesField->getHelp(),
                'disabled' => $stylesField->isDisabled(),
                'hidden' => $stylesField->getHidden(),
                'translatable' => $field->isTranslatable(),
                // null = a picker whose options are added per read (withPickerOptions);
                // a field's own config from the database always wins.
                'config' => $field->getConfig() ?? (in_array($fieldTypeName, self::PICKER_FIELD_TYPES, true)
                    ? null
                    : $this->getFieldConfig($this->asString($fieldTypeName))),
                'translations' => [],
            ];

            if ($field->isTranslatable()) {
                // A text: one entry per language that has one
                foreach ($texts[$fieldName] ?? [] as $languageId => $content) {
                    $fieldData['translations'][] = [
                        'language_id' => $languageId,
                        'language_code' => $localeOf[$languageId] ?? '',
                        'content' => $content,
                    ];
                }
            } else {
                // A property: one value for everybody (null = not set)
                $fieldData['value'] = $properties[$fieldName] ?? null;
                $slots = $this->structures->slots($fieldName, $properties[$fieldName] ?? '', false);
                if ($slots !== null) {
                    // A structured property (a select's options): the texts of its items, by item and language
                    $fieldData['item_texts'] = array_map(function (array $slot) use ($texts, $localeOf): array {
                        $byLanguage = [];
                        foreach ($texts[$slot['key']] ?? [] as $languageId => $content) {
                            $byLanguage[] = ['language_id' => $languageId, 'language_code' => $localeOf[$languageId] ?? '', 'content' => $content];
                        }

                        return ['item_id' => $slot['id'], 'child_id' => $slot['child'], 'part' => $slot['part'], 'translations' => $byLanguage];
                    }, $slots);
                }
            }

            $formattedFields[] = $fieldData;
        }

        return $formattedFields;
    }

    /**
     * Get field configuration based on field type
     * 
     * @param string $fieldType The field type
     * @return array<string, mixed> The field configuration
     */
    private function getFieldConfig(string $fieldType): array
    {
        $options = [];
        if ($fieldType === 'select-group') {
            // format ["value" => "group_id", "text" => "group_name"]
            $options = $this->getGroups();
        }
        if ($fieldType === 'select-data_table') {
            // format ["value" => "data_table_id", "text" => "data_table_name"]
            $options = $this->getDataTables();
        }
        if ($fieldType === 'select-page-keyword') {
            // format ["value" => "page_id", "text" => "page_keyword"]
            $options = $this->getPageKeywords();
        }
        if ($fieldType === 'select-image') {
            // format ["value" => "file_path", "text" => "file_name"]
            $options = $this->getImages();
        }
        if ($fieldType === 'select-video') {
            // format ["value" => "file_path", "text" => "file_name"]
            $options = $this->getVideos();
        }
        $config = [];

        if (in_array($fieldType, ['select-group', 'select-data_table', 'select-css', 'select-page-keyword', 'select-image', 'select-video'])) {
            $config = [
                'multiSelect' => in_array($fieldType, ['select-group', 'select-css']),
                'creatable' => in_array($fieldType, ['select-css', 'select-page-keyword', 'select-image', 'select-video']),
                'separator' => in_array($fieldType, ['select-css']) ? ' ' : ',',
                'options' => $options
            ];

            // Add API URL for CSS classes to allow frontend to fetch on demand
            if ($fieldType === 'select-css') {
                $config['apiUrl'] = '/cms-api/v1/frontend/css-classes';
            }

            if ($fieldType === 'select-page-keyword') {
                $config['searchable'] = true;
                $config['clearable'] = true;
            }
        }

        return $config;
    }

    /**
     * Get groups for select-group field type
     * 
     * @return list<array<string, mixed>> The groups formatted as options
     */
    private function getGroups(): array
    {
        $cacheKey = "groups";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_GROUPS)
            ->getList(
                $cacheKey,
                function () {
                    $qb = $this->entityManager->createQueryBuilder();
                    $qb->select('g.id, g.name')
                        ->from(Group::class, 'g')
                        ->orderBy('g.name', 'ASC');

                    /** @var list<array{id: mixed, name: mixed}> $groups */
                    $groups = $qb->getQuery()->getResult();

                    return array_map(fn (array $group): array => [
                        'value' => $this->asString($group['id']),
                        'text' => $group['name']
                    ], $groups);
                }
            );
    }

    /**
     * Get data tables for select-data_table field type
     * 
     * @return list<array<string, mixed>> The data tables formatted as options
     */
    private function getDataTables(): array
    {
        $cacheKey = "data_tables";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->getList(
                $cacheKey,
                function () {
                    $qb = $this->entityManager->createQueryBuilder();
                    $qb->select('dt.id, dt.name, dt.displayName')
                        ->from(DataTable::class, 'dt')
                        ->orderBy('dt.displayName', 'ASC')
                        ->addOrderBy('dt.name', 'ASC');

                    /** @var list<array{id: mixed, name: mixed, displayName: mixed}> $dataTables */
                    $dataTables = $qb->getQuery()->getResult();

                    return array_map(function (array $table): array {
                        $id = $this->asString($table['id']);
                        $name = $this->asString($table['name']);
                        $displayName = trim($this->asString($table['displayName'] ?? ''));
                        $label = $displayName !== '' ? $displayName : $name;

                        return [
                            'value' => $id,
                            'text' => sprintf('%s (#%s, table %s)', $label, $id, $name),
                        ];
                    }, $dataTables);
                }
            );
    }

    /**
     * Get page keywords for select-page-keyword field type
     *
     * @return list<array<string, mixed>> The page keywords formatted as options
     */
    public function getPageKeywords(): array
    {
        $cacheKey = "page_keywords";
        return $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->getList(
                $cacheKey,
                function () {
                    $qb = $this->entityManager->createQueryBuilder();
                    $qb->select('p.id, p.keyword')
                        ->from(Page::class, 'p')
                        ->where('p.keyword IS NOT NULL')
                        ->orderBy('p.keyword', 'ASC');

                    /** @var list<array{id: mixed, keyword: mixed}> $pages */
                    $pages = $qb->getQuery()->getResult();

                    return array_map(fn (array $page): array => [
                        'value' => $page['keyword'],
                        'text' => $page['keyword']
                    ], $pages);
                }
            );
    }

    /**
     * Get images for select-image field type
     *
     * @return list<array<string, mixed>> The images formatted as options with relative paths
     */
    private function getImages(): array
    {
        $cacheKey = "images_list_" . $this->assetScopeKey();
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ASSETS)
            ->getList(
                $cacheKey,
                function () {
                    // Get all assets and filter for image types
                    $allAssets = $this->adminAssetService->getAllAssets(1, 1000); // Get first 1000 assets for initial load
                    /** @var list<array<string, mixed>> $assetList */
                    $assetList = is_array($allAssets['assets'] ?? null) ? $allAssets['assets'] : [];

                    $images = array_filter(
                        $assetList,
                        fn (array $asset): bool => $this->assetIsOfKind($asset, 'image/', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'])
                    );

                    return array_map(function (array $image): array {
                        return [
                            // The ACL-enforced delivery URL, not the raw storage
                            // path: assets no longer live under the document root.
                            'value' => $image['url'] ?? null,
                            'text' => $this->assetPickerLabel($image)
                        ];
                    }, array_values($images));
                }
            );
    }

    /**
     * Pickers list only the assets the caller may manage, so their cache is
     * per access scope.
     */
    private function assetScopeKey(): string
    {
        $ids = $this->assetAccessService->manageableAssetIdsOrNull();

        return $ids === null ? 'all' : md5(implode(',', $ids));
    }

    /**
     * Picker label: the asset's name (or uuid) plus the extension of its
     * MIME type, e.g. `team-photo.png`.
     *
     * @param array<string, mixed> $asset
     */
    private function assetPickerLabel(array $asset): string
    {
        $base = $this->asString($asset['name'] ?? '');

        return AssetStorageService::withExtension(
            $base !== '' ? $base : $this->asString($asset['uuid'] ?? ''),
            $this->asStringOrNull($asset['mime_type'] ?? null)
        );
    }

    /**
     * Whether an asset (API shape) is of a media kind: by its recorded MIME
     * type, else by its name's extension (folder-era rows have no MIME type;
     * uuid-stored files have no extension on disk).
     *
     * @param array<string, mixed> $asset
     * @param list<string> $extensions
     */
    private function assetIsOfKind(array $asset, string $mimePrefix, array $extensions): bool
    {
        $mimeType = $this->asString($asset['mime_type'] ?? '');
        if ($mimeType !== '' && $mimeType !== 'application/octet-stream') {
            return str_starts_with($mimeType, $mimePrefix);
        }

        $extension = strtolower(pathinfo($this->asString($asset['name'] ?? ''), PATHINFO_EXTENSION));

        return in_array($extension, $extensions, true);
    }

    /**
     * Get videos for select-video field type
     *
     * @return list<array<string, mixed>> The videos formatted as options with relative paths
     */
    private function getVideos(): array
    {
        $cacheKey = "videos_list_" . $this->assetScopeKey();
        return $this->cache
            ->withCategory(CacheService::CATEGORY_ASSETS)
            ->getList(
                $cacheKey,
                function () {
                    // Get all assets and filter for video types
                    $allAssets = $this->adminAssetService->getAllAssets(1, 1000); // Get first 1000 assets for initial load
                    /** @var list<array<string, mixed>> $assetList */
                    $assetList = is_array($allAssets['assets'] ?? null) ? $allAssets['assets'] : [];

                    $videos = array_filter(
                        $assetList,
                        fn (array $asset): bool => $this->assetIsOfKind($asset, 'video/', ['mp4', 'avi', 'mov', 'wmv', 'flv', 'webm'])
                    );

                    return array_map(function (array $video): array {
                        return [
                            // The ACL-enforced delivery URL, not the raw storage
                            // path: assets no longer live under the document root.
                            'value' => $video['url'] ?? null,
                            'text' => $this->assetPickerLabel($video)
                        ];
                    }, array_values($videos));
                }
            );
    }

    /**
     * Save the texts and the properties of a section.
     *
     * A text field (`translatable`) goes in `$contentFields` with its language, a property in `$propertyFields`; a
     * field in the wrong list is refused (`400 field_is_property` / `field_is_text`). The texts of the items of a
     * structured property (the labels of a select's options) go in `$itemTexts`, after the property is stored.
     *
     * @param Section $section The section entity
     * @param list<array<string, mixed>> $contentFields Text fields: `fieldId`, `languageId`, `value`
     * @param list<array<string, mixed>> $propertyFields Property fields: `fieldId`, `value`
     * @param list<array<string, mixed>> $itemTexts Item texts: `fieldId` (the structured property), `itemId`, optional `childId` (a child item such as a control's choice) and `part`, `languageId`, `value`
     * @throws ServiceException If validation fails
     */
    public function updateSectionFields(Section $section, array $contentFields, array $propertyFields, array $itemTexts = []): void
    {
        // A structured data_config that cannot be read is refused before any table binding.
        $this->assertDataConfigSaveValid($propertyFields);

        // F07: an editor may bind only tables their role can read, and (C8) only the
        // plugin resources they hold the view grant on; checked before anything is written.
        $this->tableBindingGuard->assertPropertyFieldsBindable(
            $propertyFields,
            (string) $section->getStyle()?->getName(),
            $contentFields,
        );

        // A list (entry-form-list, data-view) is checked against its table: a mistake is told to the
        // author now instead of showing as a broken list to the visitors.
        $this->listConfigValidator->assertSectionSaveValid($section, $propertyFields);

        // Validate that all fields belong to the section's style
        $allFieldIds = array_map(fn ($v): int => $this->asInt($v), array_merge(
            array_column($contentFields, 'fieldId'),
            array_column($propertyFields, 'fieldId'),
            array_column($itemTexts, 'fieldId')
        ));

        $style = $section->getStyle();
        if (!empty($allFieldIds) && $style !== null) {
            $this->validateStyleFields($allFieldIds, (int) $style->getId(), $this->entityManager);
        }

        // The form input/section `name` field doubles as the human label. Capture
        // its new value up-front so renaming an input on Save propagates to the
        // stored data the same way renaming a form propagates to its data table
        // (issue #56).
        $isFormSection = $this->dataTableService->isFormSection($section);
        $nameUpdate = $this->extractDisplayNameUpdate($propertyFields);

        // Write the texts, the properties and the texts of the items of structured properties
        $this->writeSectionFields((int) $section->getId(), $contentFields, $propertyFields, $itemTexts);

        if ($nameUpdate !== null) {
            if ($isFormSection) {
                // Form section: its name drives the data table display name (auto
                // source only; a manually-locked table is left untouched).
                $this->dataTableService->updateDataTableDisplayName($section, $nameUpdate);
            } else {
                // Form input section: its name drives the auto display_name of the
                // immutable section_<id> column. No-op when no column exists yet or
                // the label is manually locked. Bust the affected tables' caches so
                // the Data browser + variable picker reflect the new label.
                $this->bustDataTableCaches($this->dataColumnService->renameAutoColumnByFieldKey(
                    'section_' . (int) $section->getId(),
                    $nameUpdate
                ));
            }
        }

        if (!$isFormSection) {
            // The input type decides how the stored text of the column is compared
            // and sorted in lists, so the column's declared type follows the input.
            $this->bustDataTableCaches($this->dataColumnService->syncValueTypeForInputSection($section));
        }

        // Invalidate section cache after updates
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_SECTION, (int) $section->getId());
        $this->cache
            ->withCategory(CacheService::CATEGORY_SECTIONS)
            ->invalidateAllListsInCategory();
        $pageIds = $this->sectionRepository->getPageIdsContainingSection((int) $section->getId());
        $this->navigationCacheInvalidator->invalidateForPageIds($pageIds);
    }

    /**
     * The values a save adds to an option catalogue that the records of the input already hold.
     *
     * An option value is the code in participant records and names one answer for as long as it exists (text store,
     * item identity): a value added that old records hold reads, in those records, as the new option. The save is not
     * refused; the editor is told, so an author who means a different answer can pick another value.
     *
     * @param list<array<string, mixed>> $propertyFields the property fields of a save: `fieldId`, `value`
     *
     * @return list<array{field: string, values: list<string>}> one entry per option catalogue that adds held values
     */
    public function reusedOptionValues(Section $section, array $propertyFields): array
    {
        $sectionId = (int) $section->getId();
        $reused = [];
        foreach ($propertyFields as $fieldData) {
            $fieldId = $fieldData['fieldId'] ?? null;
            $json = $fieldData['value'] ?? null;
            if (!is_numeric($fieldId) || !is_string($json)) {
                continue;
            }
            $field = $this->entityManager->getRepository(Field::class)->find((int) $fieldId);
            if (!$field instanceof Field) {
                continue;
            }
            $name = (string) $field->getName();
            // Only an option catalogue: the item id is the answer code (a list column's id names an input instead)
            if (($this->structures->declarations()[$name][0]['id'] ?? null) !== 'value') {
                continue;
            }
            $stored = $this->properties->ofSections([$sectionId], [$name])[$sectionId][$name] ?? '';
            $added = array_values(array_diff($this->optionValuesOf($name, $json), $this->optionValuesOf($name, $stored)));
            if ($added === []) {
                continue;
            }
            $held = $this->dataColumnService->valuesHeldByColumn(FormFieldKeyResolver::FIELD_KEY_PREFIX . $sectionId, $added);
            if ($held !== []) {
                $reused[] = ['field' => $name, 'values' => $held];
            }
        }

        return $reused;
    }

    /**
     * @return list<string> the values of the options of a stored catalogue, each once, in order
     */
    private function optionValuesOf(string $fieldName, string $json): array
    {
        return array_values(array_unique(array_column($this->structures->slots($fieldName, $json, false) ?? [], 'id')));
    }

    /**
     * Write the texts, the properties and the item texts of one save to the stores.
     *
     * @param list<array<string, mixed>> $contentFields
     * @param list<array<string, mixed>> $propertyFields
     * @param list<array<string, mixed>> $itemTexts
     * @throws ServiceException 400 `field_is_property`, `field_is_text`, `language_unknown`, `text_in_structure`, `text_item_unknown`
     */
    private function writeSectionFields(int $sectionId, array $contentFields, array $propertyFields, array $itemTexts): void
    {
        foreach ($contentFields as $fieldData) {
            $field = $this->fieldOf($fieldData['fieldId'] ?? null);
            if (!$field->isTranslatable()) {
                throw new ServiceException('field_is_property', 400, ['code' => 'field_is_property', 'field' => $field->getName()]);
            }
            $this->fieldValues->writeSectionField(
                $sectionId,
                $field,
                $this->languageIdOf($fieldData['languageId'] ?? null),
                $this->asString($fieldData['value'] ?? null),
            );
        }

        foreach ($propertyFields as $fieldData) {
            $field = $this->fieldOf($fieldData['fieldId'] ?? null);
            if ($field->isTranslatable()) {
                throw new ServiceException('field_is_text', 400, ['code' => 'field_is_text', 'field' => $field->getName()]);
            }
            $value = $fieldData['value'] ?? null;
            $this->fieldValues->writeSectionField(
                $sectionId,
                $field,
                null,
                is_bool($value) ? ($value ? '1' : '0') : $this->asString($value),
            );
        }

        foreach ($itemTexts as $itemText) {
            $field = $this->fieldOf($itemText['fieldId'] ?? null);
            $part = $itemText['part'] ?? null;
            $childId = $itemText['childId'] ?? null;
            $this->fieldValues->writeSectionItemText(
                $sectionId,
                $this->asString($field->getName()),
                $this->asString($itemText['itemId'] ?? null),
                is_string($part) && $part !== '' ? $part : null,
                $this->languageIdOf($itemText['languageId'] ?? null),
                $this->asString($itemText['value'] ?? null),
                is_scalar($childId) && (string) $childId !== '' ? (string) $childId : null,
            );
        }
    }

    /**
     * @throws ServiceException 404 when the field does not exist
     */
    /**
     * @param list<array<string, mixed>> $propertyFields
     */
    private function assertDataConfigSaveValid(array $propertyFields): void
    {
        foreach ($propertyFields as $fieldData) {
            $field = $this->entityManager->getRepository(Field::class)->find($this->asInt($fieldData['fieldId'] ?? null));
            if (!$field instanceof Field || $field->getName() !== SectionSettings::DATA_CONFIG) {
                continue;
            }
            $value = $fieldData['value'] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $problems = $this->dataConfigValidator->problems($value);
            if ($problems === []) {
                continue;
            }
            $first = $problems[0];
            throw ServiceException::withText(
                $first['code'],
                'The data_config of this section cannot be read.',
                \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST,
                ['path' => $first['path']],
            );
        }
    }

    private function fieldOf(mixed $fieldId): Field
    {
        $field = $this->entityManager->getRepository(Field::class)->find($this->asInt($fieldId));
        if (!$field instanceof Field) {
            $this->throwNotFound('Field not found');
        }

        return $field;
    }

    /**
     * @throws ServiceException 400 `language_unknown` when the language does not exist
     */
    private function languageIdOf(mixed $languageId): int
    {
        $id = $this->asInt($languageId);
        if ($id <= 0 || $this->entityManager->getRepository(Language::class)->findLive($id) === null) {
            throw new ServiceException('language_unknown', 400, ['code' => 'language_unknown', 'language_id' => $id]);
        }

        return $id;
    }

    /**
     * Drop the cached data of tables whose columns changed, so the Data browser,
     * the variable picker and the lists show the change.
     *
     * @param list<int> $tableIds
     */
    private function bustDataTableCaches(array $tableIds): void
    {
        foreach ($tableIds as $tableId) {
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, $tableId);
        }
        if ($tableIds !== []) {
            $this->cache
                ->withCategory(CacheService::CATEGORY_DATA_TABLES)
                ->invalidateAllListsInCategory();
        }
    }

    /**
     * Extract displayName update from field updates
     * 
     * @param list<array<string, mixed>> $propertyFields Property fields
     * @return string|null The new displayName value if found
     */
    private function extractDisplayNameUpdate(array $propertyFields): ?string
    {
        // Check the updates of both kinds of fields for the displayName field
        foreach ($propertyFields as $fieldUpdate) {
            // Find the field entity to check its name
            $fieldId = $fieldUpdate['fieldId'] ?? null;
            $field = $this->entityManager->getRepository(Field::class)->find($fieldId);

            if ($field && $field->getName() === 'name') {
                // the display name is the value of the `name` property
                $content = $fieldUpdate['value'] ?? null;
                if ($content) {
                    return $this->asString($content);
                }
            }
        }

        return null;
    }
}
