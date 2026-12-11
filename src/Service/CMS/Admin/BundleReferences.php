<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Asset;
use App\Entity\DataTable;
use App\Entity\Field;
use App\Entity\Group;
use App\Entity\Page;
use App\Entity\Section;
use App\Exception\ServiceException;
use App\Repository\SectionRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\Core\BaseService;
use App\Service\Text\PropertyStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The portable references of a bundle, written on export and resolved on import: the one place that knows them.
 *
 * - `@section:<section name>` stands for an install-specific number: the `table` of a `data_config` entry that is
 *   owned by a form section of the bundle (a table is named by the id of its form section), and the `data_table`
 *   property of a data view that shows such a table. The import turns the token into the id of the section or table
 *   it has just created.
 * - `@table:<table name>` stands for the id of a data table that has a name, in the `data_table` property of a data
 *   view. The destination looks the table up by name; a name it does not have refuses the import.
 *
 * Export rewrites the numbers to tokens ({@see rewriteForExport()}); validation lists what a bundle names
 * ({@see collectTokens()}); import resolves the tokens once every section exists ({@see relinkDataConfigs()},
 * {@see relinkTableProperties()}). Both directions live here so a reference has one home. The sections it reads and
 * writes are bundle nodes: their `properties` map carries `data_config` and `data_table`.
 *
 * The column keys inside a list ({@see \App\Service\CMS\FormList\FormListPortability}) and the columns of an entry
 * table ({@see \App\Service\CMS\FormList\EntryTablePortability}) are mapped by their own classes, in both directions,
 * after the references here are resolved.
 */
class BundleReferences extends BaseService
{
    public const SECTION = '@section:';
    public const TABLE = '@table:';
    /** A page by its keyword (menus, actions). */
    public const PAGE = '@page:';
    /** An asset by its uuid: unique, the file name on disk, kept by an asset bundle across instances. */
    public const ASSET = '@asset:';
    /** A group by its name. */
    public const GROUP = '@group:';

    /** The reference of a page, an asset or a group: `@page:<keyword>`, `@asset:<uuid>`, `@group:<name>`. */
    public static function to(string $prefix, string $name): string
    {
        return $prefix . $name;
    }

    /**
     * The name a reference of one kind carries, or null when the value is no reference of that kind.
     */
    public static function nameOf(string $prefix, mixed $value): ?string
    {
        if (!is_string($value) || !str_starts_with($value, $prefix)) {
            return null;
        }
        $name = substr($value, strlen($prefix));

        return $name === '' ? null : $name;
    }

    /** @var array<string, ?Field> */
    private array $fieldByName = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SectionRepository $sectionRepository,
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly PropertyStore $properties,
        private readonly PageBundleReader $reader,
    ) {
    }

    // ---- the things of this install a token names ----------------------------------------------------------------

    /**
     * The group `@group:<name>` names on this install; null when it has none or the value is no group token.
     * Menus, assets, actions and pages resolve their groups here and nowhere else.
     */
    public function groupOf(mixed $token): ?Group
    {
        $name = self::nameOf(self::GROUP, $token);
        $group = $name === null ? null : $this->entityManager->getRepository(Group::class)->findOneBy(['name' => $name]);

        return $group instanceof Group ? $group : null;
    }

    /**
     * The page with this keyword on this install, null when it has none. A caller that adds a keyword prefix to a
     * `@page:<keyword>` token passes the prefixed keyword.
     */
    public function pageOf(string $keyword): ?Page
    {
        $page = $keyword === '' ? null : $this->entityManager->getRepository(Page::class)->findOneBy(['keyword' => $keyword]);

        return $page instanceof Page ? $page : null;
    }

    /**
     * The asset `@asset:<uuid>` names on this install, one marked deleted included (its uuid is taken: an import never
     * overwrites it); null when it has none or the value is no asset token.
     */
    public function assetOf(mixed $token): ?Asset
    {
        $uuid = self::nameOf(self::ASSET, $token);
        $asset = $uuid === null ? null : $this->entityManager->getRepository(Asset::class)->findOneBy(['uuid' => $uuid]);

        return $asset instanceof Asset ? $asset : null;
    }

    /**
     * The data table `@table:<name>` names on this install; null when it has none or the value is no table token.
     */
    public function tableOf(mixed $token): ?DataTable
    {
        $name = self::nameOf(self::TABLE, $token);

        return $name === null ? null : $this->dataService->getDataTableByName($name);
    }

    // ---- the token form ----------------------------------------------------------------------------------------

    public static function section(string $name): string
    {
        return self::SECTION . $name;
    }

    public static function table(string $name): string
    {
        return self::TABLE . $name;
    }

    /** The section name of an `@section:` token, null for any other text. */
    public static function sectionNameOf(string $value): ?string
    {
        return self::nameAfter($value, self::SECTION);
    }

    /** The table name of an `@table:` token, null for any other text. */
    public static function tableNameOf(string $value): ?string
    {
        return self::nameAfter($value, self::TABLE);
    }

    /** Whether the text is a reference token of any kind. */
    public static function isToken(string $value): bool
    {
        return self::sectionNameOf($value) !== null || self::tableNameOf($value) !== null;
    }

    private static function nameAfter(string $value, string $prefix): ?string
    {
        $value = trim($value);

        return str_starts_with($value, $prefix) && strlen($value) > strlen($prefix) ? substr($value, strlen($prefix)) : null;
    }

    // ---- export --------------------------------------------------------------------------------------------------

    /**
     * Walk the raw hierarchical section tree (which still carries database ids) and record `section id -> name` plus a
     * per-name count, so the export can detect a section name that is not unique (the `@section:` token would be
     * ambiguous on import).
     *
     * @param array<int, array<string, mixed>> $sections
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param-out array<int, string> $idToName
     * @param-out array<string, int> $nameCounts
     */
    public function collectSectionIndex(array $sections, array &$idToName, array &$nameCounts): void
    {
        foreach ($sections as $section) {
            $id = $section['id'] ?? null;
            $name = $this->asString($section['section_name'] ?? '');
            if (is_numeric($id) && $name !== '') {
                // A section may appear on several bundle pages (the wizard reuses the form section on the admin
                // detail page): count each section id once, so reuse is no name collision
                if (!isset($idToName[(int) $id])) {
                    $idToName[(int) $id] = $name;
                    $nameCounts[$name] = ($nameCounts[$name] ?? 0) + 1;
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectSectionIndex($this->reader->asSectionList($section['children']), $idToName, $nameCounts);
            }
        }
    }

    /**
     * Rewrite the numbers of the exported section nodes to references: a numeric `table` in `data_config` that names
     * an in-bundle form section becomes `@section:<name>`; the `data_table` property of a data view becomes
     * `@section:<owner name>` (a table of an in-bundle form) or `@table:<name>` (a named table). Records the form
     * sections that own a referenced table, so the caller can export their tables.
     *
     * A reference to a table that has neither stays a number: it points at install-local data a bundle cannot carry
     * ({@see collectNumericTableRefs()} lists them).
     *
     * @param array<int, array<string, mixed>> $sections exported nodes
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, array<string, mixed>> $sections
     * @param-out array<int, true> $ownerTableIds
     */
    public function rewriteForExport(array &$sections, array $idToName, array $nameCounts, array &$ownerTableIds): void
    {
        foreach ($sections as &$section) {
            $style = $this->asString($section['style_name'] ?? '');
            $properties = is_array($section['properties'] ?? null) ? $section['properties'] : [];
            $changed = false;

            if (isset($properties['data_config'])) {
                $rewritten = $this->rewriteDataConfigForExport($properties['data_config'], $idToName, $nameCounts, $ownerTableIds);
                if ($rewritten !== null) {
                    $properties['data_config'] = $rewritten;
                    $changed = true;
                }
            }
            if ($style !== StyleNames::STYLE_ENTRY_RECORD_FORM && $this->isDataTableFieldStyle($style) && isset($properties['data_table'])) {
                $token = $this->tableTokenForExport($properties['data_table'], $idToName, $nameCounts, $ownerTableIds);
                if ($token !== null) {
                    $properties['data_table'] = $token;
                    $changed = true;
                }
            }
            if ($changed) {
                $section['properties'] = $properties;
            }

            if (is_array($section['children'] ?? null)) {
                $children = $this->reader->asSectionList($section['children']);
                $this->rewriteForExport($children, $idToName, $nameCounts, $ownerTableIds);
                $section['children'] = $children;
            }
        }
        unset($section);
    }

    /**
     * The reference for the `data_table` property of a data view (a table id), or null when the number stays.
     *
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, true> $ownerTableIds
     */
    private function tableTokenForExport(mixed $value, array $idToName, array $nameCounts, array &$ownerTableIds): ?string
    {
        if (!is_scalar($value) || !is_numeric((string) $value)) {
            return null;
        }
        $dataTable = $this->dataService->getDataTableById((int) $value);
        if ($dataTable === null) {
            return null;
        }
        $tableName = (string) $dataTable->getName();
        if (!is_numeric($tableName)) {
            return self::table($tableName);
        }

        $ownerId = (int) $tableName;
        $ownerName = $idToName[$ownerId] ?? null;
        if ($ownerName === null) {
            return null;
        }
        $this->assertUniqueOwnerName($ownerName, $ownerId, $nameCounts);
        $ownerTableIds[$ownerId] = true;

        return self::section($ownerName);
    }

    /**
     * The `data_config` of a node with its in-bundle table references rewritten, as a decoded list or object; null
     * when nothing changed (or the value holds no JSON).
     *
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, true> $ownerTableIds
     * @return array<array-key, mixed>|null
     */
    private function rewriteDataConfigForExport(mixed $dataConfig, array $idToName, array $nameCounts, array &$ownerTableIds): ?array
    {
        $decoded = $this->decodedConfig($dataConfig);
        if ($decoded === null) {
            return null;
        }

        $changed = false;
        $this->rewriteTableReferences($decoded, $idToName, $nameCounts, $ownerTableIds, $changed);

        return $changed ? $decoded : null;
    }

    /**
     * Replaces, in place, every numeric `table` member that names an owner section of the bundle by its `@section:` token.
     *
     * @param array<array-key, mixed> $node
     * @param array<int, string> $idToName
     * @param array<string, int> $nameCounts
     * @param array<int, true> $ownerTableIds
     * @param-out array<int, true> $ownerTableIds
     */
    private function rewriteTableReferences(array &$node, array $idToName, array $nameCounts, array &$ownerTableIds, bool &$changed): void
    {
        foreach ($node as $key => &$value) {
            if ($key === 'table' && is_numeric($value) && isset($idToName[(int) $value])) {
                $ownerId = (int) $value;
                $ownerName = $idToName[$ownerId];
                $this->assertUniqueOwnerName($ownerName, $ownerId, $nameCounts);
                $value = self::section($ownerName);
                $ownerTableIds[$ownerId] = true;
                $changed = true;
            } elseif (is_array($value)) {
                $this->rewriteTableReferences($value, $idToName, $nameCounts, $ownerTableIds, $changed);
            }
        }
        unset($value);
    }

    /**
     * @param array<string, int> $nameCounts
     */
    private function assertUniqueOwnerName(string $ownerName, int $ownerId, array $nameCounts): void
    {
        if (($nameCounts[$ownerName] ?? 0) > 1) {
            $this->throwBadRequest(sprintf(
                'Cannot export: the data-owning form section "%s" (id %d) shares its name with another section in the bundle, so its data link cannot be made portable. Rename it to a unique name and export again.',
                $ownerName,
                $ownerId
            ));
        }
    }

    // ---- validation ------------------------------------------------------------------------------------------------

    /**
     * Every reference the section nodes name: the owner sections of `@section:` tokens and the tables of `@table:`
     * tokens, in `data_config` and in the `data_table` property (recursively).
     *
     * @param array<int, array<string, mixed>> $sections bundle nodes
     * @param array<string, true> $sectionOwners
     * @param array<string, true> $tableNames
     * @param-out array<string, true> $sectionOwners
     * @param-out array<string, true> $tableNames
     */
    public function collectTokens(array $sections, array &$sectionOwners, array &$tableNames): void
    {
        foreach ($sections as $section) {
            $properties = is_array($section['properties'] ?? null) ? $section['properties'] : [];

            $decoded = $this->decodedConfig($properties['data_config'] ?? null);
            if ($decoded !== null) {
                $this->collectConfigTokens($decoded, $sectionOwners, $tableNames);
            }
            $dataTable = BundlePropertyValue::toStored($properties['data_table'] ?? null);
            if ($dataTable !== null) {
                $this->collectValueToken($dataTable, $sectionOwners, $tableNames);
            }

            if (is_array($section['children'] ?? null)) {
                $this->collectTokens($this->reader->asSectionList($section['children']), $sectionOwners, $tableNames);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, true> $sectionOwners
     * @param array<string, true> $tableNames
     * @param-out array<string, true> $sectionOwners
     * @param-out array<string, true> $tableNames
     */
    private function collectConfigTokens(array $node, array &$sectionOwners, array &$tableNames): void
    {
        foreach ($node as $key => $value) {
            if ($key === 'table' && is_string($value)) {
                $this->collectValueToken($value, $sectionOwners, $tableNames);
            } elseif (is_array($value)) {
                $this->collectConfigTokens($value, $sectionOwners, $tableNames);
            }
        }
    }

    /**
     * @param array<string, true> $sectionOwners
     * @param array<string, true> $tableNames
     * @param-out array<string, true> $sectionOwners
     * @param-out array<string, true> $tableNames
     */
    private function collectValueToken(string $value, array &$sectionOwners, array &$tableNames): void
    {
        $owner = self::sectionNameOf($value);
        if ($owner !== null) {
            $sectionOwners[$owner] = true;

            return;
        }
        $table = self::tableNameOf($value);
        if ($table !== null) {
            $tableNames[$table] = true;
        }
    }

    /**
     * `section name -> numeric data_table id` of every data view whose `data_table` property stayed a number (the
     * export could not make it portable).
     *
     * @param array<int, array<string, mixed>> $sections bundle nodes
     * @param array<string, int> $numericRefs
     * @param-out array<string, int> $numericRefs
     */
    public function collectNumericTableRefs(array $sections, array &$numericRefs): void
    {
        foreach ($sections as $section) {
            if ($this->isDataTableFieldStyle($this->asString($section['style_name'] ?? ''))) {
                $properties = is_array($section['properties'] ?? null) ? $section['properties'] : [];
                $dataTable = BundlePropertyValue::toStored($properties['data_table'] ?? null);
                if ($dataTable !== null && is_numeric($dataTable)) {
                    $name = $this->asString($section['section_name'] ?? '');
                    $numericRefs[$name !== '' ? $name : 'entry-table'] = (int) $dataTable;
                }
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectNumericTableRefs($this->reader->asSectionList($section['children']), $numericRefs);
            }
        }
    }

    // ---- import ------------------------------------------------------------------------------------------------------

    /**
     * Replace every `@section:<owner>` token (and `@table:<name>`) in the `data_config` of the imported sections with
     * the id of the owner's new section (or the table name). Runs after all sections exist, so a reference across
     * pages resolves.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     * @throws ServiceException 400 `bundle_reference` for an owner the import has not created
     */
    public function relinkDataConfigs(array $newSectionIds, array $sourceNameToNewId): void
    {
        $field = $this->field('data_config');
        if ($field === null) {
            return;
        }
        foreach ($this->properties->ofSections($newSectionIds, ['data_config']) as $sectionId => $byName) {
            $dataConfig = $byName['data_config'] ?? null;
            if ($dataConfig === null || !str_contains($dataConfig, '@')) {
                continue;
            }
            $resolved = $this->resolveDataConfig($dataConfig, $sourceNameToNewId);
            if ($resolved !== $dataConfig) {
                $this->properties->writeSection($sectionId, (int) $field->getId(), $resolved);
            }
        }
    }

    /**
     * Replace the `@section:<owner>` / `@table:<name>` token stored in the `data_table` property of the imported data
     * views with the id of the table: the owner's new table (created here when the bundle carries no rows) or the named
     * table of this install. Runs after {@see PageBundleDataTables::restoreDataTables()}, so a table the bundle
     * carries already exists; the property must hold a real `data_tables.id` either way.
     *
     * @param list<int> $newSectionIds
     * @param array<string, int> $sourceNameToNewId
     * @throws ServiceException 400 `bundle_reference` for an owner or a table that does not exist
     */
    public function relinkTableProperties(array $newSectionIds, array $sourceNameToNewId): void
    {
        $field = $this->field('data_table');
        if ($field === null) {
            return;
        }
        foreach ($this->properties->ofSections($newSectionIds, ['data_table']) as $sectionId => $byName) {
            $value = $byName['data_table'] ?? '';
            if (!self::isToken($value)) {
                continue;
            }
            $tableId = $this->tableIdOf($value, $sourceNameToNewId);
            $this->properties->writeSection($sectionId, (int) $field->getId(), (string) $tableId);
        }
    }

    /**
     * @param array<string, int> $sourceNameToNewId
     */
    private function tableIdOf(string $token, array $sourceNameToNewId): int
    {
        $ownerName = self::sectionNameOf($token);
        if ($ownerName !== null) {
            $newOwnerId = $sourceNameToNewId[$ownerName] ?? null;
            $ownerSection = $newOwnerId === null ? null : $this->sectionRepository->find($newOwnerId);
            if (!$ownerSection instanceof Section) {
                throw BundleEnvelope::referenceRefusal([[
                    'path' => 'data_table',
                    'code' => BundleEnvelope::CODE_REFERENCE,
                    'message' => sprintf('%s is not a section of the bundle', $token),
                ]]);
            }
            $dataTable = $this->dataTableService->createDataTableForFormSection($ownerSection);
            if ($dataTable === null) {
                throw ServiceException::withText(
                    'bundle_table_create_failed',
                    sprintf('Import failed: could not create the data table owned by section "%s".', $ownerName),
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                    ['owner_section_name' => $ownerName]
                );
            }

            return (int) $dataTable->getId();
        }

        $tableName = (string) self::tableNameOf($token);
        $table = $this->dataService->getDataTableByName($tableName);
        if ($table === null) {
            throw BundleEnvelope::referenceRefusal([[
                'path' => 'data_table',
                'code' => BundleEnvelope::CODE_REFERENCE,
                'message' => sprintf('%s does not exist', $token),
            ]]);
        }

        return (int) $table->getId();
    }

    /**
     * Resolve the tokens in the `table` entries of one `data_config` text.
     *
     * @param array<string, int> $sourceNameToNewId
     * @throws ServiceException 400 `bundle_reference` for an owner that is not part of the import
     */
    private function resolveDataConfig(string $dataConfig, array $sourceNameToNewId): string
    {
        $decoded = json_decode($dataConfig, true);
        if (!is_array($decoded)) {
            return $dataConfig;
        }

        $walker = function (array &$node) use (&$walker, $sourceNameToNewId): void {
            foreach ($node as $key => &$value) {
                if ($key === 'table' && is_string($value) && self::isToken($value)) {
                    $ownerName = self::sectionNameOf($value);
                    if ($ownerName === null) {
                        $value = (string) self::tableNameOf($value);
                        continue;
                    }
                    $newId = $sourceNameToNewId[$ownerName] ?? null;
                    if ($newId === null) {
                        throw BundleEnvelope::referenceRefusal([[
                            'path' => 'data_config.table',
                            'code' => BundleEnvelope::CODE_REFERENCE,
                            'message' => sprintf('%s is not a section of the bundle', $value),
                        ]]);
                    }
                    $value = (string) $newId;
                } elseif (is_array($value)) {
                    $walker($value);
                }
            }
            unset($value);
        };
        $walker($decoded);

        $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $encoded === false ? $dataConfig : $encoded;
    }

    // ---- shared ------------------------------------------------------------------------------------------------------

    /**
     * A `data_config` value as a decoded list or object: the value itself when a bundle carries it decoded, the JSON in
     * a text otherwise; null for anything else.
     *
     * @return array<array-key, mixed>|null
     */
    private function decodedConfig(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    private function field(string $name): ?Field
    {
        if (!array_key_exists($name, $this->fieldByName)) {
            $field = $this->entityManager->getRepository(Field::class)->findOneBy(['name' => $name]);
            $this->fieldByName[$name] = $field instanceof Field ? $field : null;
        }

        return $this->fieldByName[$name];
    }

    /**
     * Styles whose `data_table` property holds a data table id: the entry styles and the two list styles.
     */
    private function isDataTableFieldStyle(string $styleName): bool
    {
        return in_array($styleName, [
            StyleNames::STYLE_ENTRY_TABLE,
            StyleNames::STYLE_ENTRY_LIST,
            StyleNames::STYLE_ENTRY_RECORD,
            StyleNames::STYLE_ENTRY_RECORD_FORM,
            ...StyleNames::LIST_STYLE_NAMES,
        ], true);
    }
}
