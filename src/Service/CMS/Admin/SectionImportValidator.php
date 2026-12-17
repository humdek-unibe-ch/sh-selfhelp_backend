<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\DataService;
use App\Service\CMS\Common\SectionSettings;
use App\Service\CMS\DataQuery\DataConfigValidator;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\Core\BaseService;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates the section nodes of an import before anything is written.
 *
 * A node is `{ section_name, style_name, properties?, texts?, children? }` (see {@see SectionExporter}). Every problem
 * of the payload is collected and refused at once (`422`, `errors: [{path, code, message}]`), so the editor can show
 * them all. A text in a locale this install does not have is no error: it is listed in `warnings` and skipped by the
 * import. A reference (`@section:<name>`, `@table:<name>`) that nothing resolves is refused as `400 bundle_reference`.
 */
class SectionImportValidator extends BaseService
{
    /** The keys a section node holds; any other key (the retired `fields` of an older shape) is refused, never ignored. */
    private const NODE_KEYS = ['section_name', 'style_name', 'properties', 'texts', 'children'];

    /** @var array<string, bool>|null field name => whether the field is a translatable text */
    private ?array $translatableByField = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly SectionTableBindingGuard $tableBindingGuard,
        private readonly FormListConfigValidator $listConfigValidator,
        private readonly DataConfigValidator $dataConfigValidator,
        private readonly StructureTexts $structureTexts,
        private readonly BundleReferences $references,
        private readonly PageBundleReader $reader,
        private readonly DataService $dataService,
    ) {
    }

    /**
     * F07: walk the import tree and refuse it when any section binds a data table the importing user's role cannot
     * read, either through a table-binding property or through the `data_config` property, or (C8) a plugin resource
     * they hold no view grant on. Runs before anything is written, so a refused import leaves the page untouched.
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @throws ServiceException HTTP 403 when a section binds an unreadable table or a plugin resource that is not bindable
     */
    public function assertImportBindingsAllowed(array $sectionsData): void
    {
        $this->assertBindingsOfNodes($sectionsData);

        // A named table a bundle points at (`@table:<name>`) is bound by the import: the editor must be able to read it
        $sectionOwners = [];
        $tableNames = [];
        $this->references->collectTokens($sectionsData, $sectionOwners, $tableNames);
        foreach (array_keys($tableNames) as $tableName) {
            $this->tableBindingGuard->assertCanBindTableName((string) $tableName);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sectionsData
     */
    private function assertBindingsOfNodes(array $sectionsData): void
    {
        foreach ($sectionsData as $sectionData) {
            $properties = is_array($sectionData['properties'] ?? null) ? $sectionData['properties'] : [];
            if (isset($properties['data_config'])) {
                $this->tableBindingGuard->assertDataConfigBindable(BundlePropertyValue::toStored($properties['data_config']));
            }
            if ($properties !== []) {
                $this->tableBindingGuard->assertImportedPropertiesBindable($properties, $this->asString($sectionData['style_name'] ?? ''));
            }

            $children = $sectionData['children'] ?? null;
            if (is_array($children) && $children !== []) {
                /** @var array<int, array<string, mixed>> $children */
                $this->assertBindingsOfNodes($children);
            }
        }
    }

    /**
     * Two-phase pre-validation entry point.
     *
     * Walks the entire import payload, collects EVERY issue into an array, and throws a single ServiceException (HTTP
     * 422) when any issue is found, so the editor can display all errors at once.
     *
     * Detected issues:
     *  - a key a section node does not hold (anything but section_name, style_name, properties, texts, children)
     *  - unknown or missing `style_name`
     *  - a property or text of a field that does not exist, or is not part of the style
     *  - a text under `properties`, a property under `texts`
     *  - a text key that is invalid, too long, or names an item the section's structured property does not have
     *  - a structured property that holds a text, or is no list of the declared shape
     *
     * Collected as warnings, not errors: a text in a locale this install does not have.
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @param bool $checkReferences whether `@section:` / `@table:` references must resolve inside this payload and
     *        this install; a bundle of several pages checks them across all pages instead
     * @return list<array{path: string, code: string, message: string}> the warnings of the import
     * @throws ServiceException HTTP 422 with `errors` in ServiceException::getData(); HTTP 400 `bundle_reference`
     */
    public function assertImportPayloadIsValid(array $sectionsData, bool $checkReferences = true): array
    {
        $schema = $this->styleSchemaService->getSchema();
        $locales = $this->reader->buildLocaleMap();

        $errors = [];
        $warnings = [];
        $this->validateNodes($sectionsData, '$.sections', $schema, $locales, $errors, $warnings);

        if ($errors !== []) {
            throw ServiceException::withText(
                'import_validation_failed',
                'Import validation failed. See `data.errors[]` for per-node details.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $errors, 'warnings' => $warnings]
            );
        }

        if ($checkReferences) {
            $this->assertReferencesResolve($sectionsData, $warnings);
        }

        return $warnings;
    }

    /**
     * Every `@section:` owner must be a section of the payload and every `@table:` name a table of this install.
     *
     * @param array<int, array<string, mixed>> $sectionsData
     * @param list<array{path: string, code: string, message: string}> $warnings
     * @throws ServiceException HTTP 400 `bundle_reference`
     */
    private function assertReferencesResolve(array $sectionsData, array $warnings): void
    {
        $sectionOwners = [];
        $tableNames = [];
        $this->references->collectTokens($sectionsData, $sectionOwners, $tableNames);
        if ($sectionOwners === [] && $tableNames === []) {
            return;
        }

        $names = [];
        $this->reader->collectBundleSectionNames($sectionsData, $names);
        $errors = [];
        foreach (array_keys($sectionOwners) as $owner) {
            if (!isset($names[$owner])) {
                $errors[] = $this->problem('$.sections', BundleEnvelope::CODE_REFERENCE, sprintf('%s is not a section of the bundle', BundleReferences::section((string) $owner)));
            }
        }
        foreach (array_keys($tableNames) as $table) {
            if ($this->dataService->getDataTableByName((string) $table) === null) {
                $errors[] = $this->problem('$.sections', BundleEnvelope::CODE_REFERENCE, sprintf('%s does not exist', BundleReferences::table((string) $table)));
            }
        }
        if ($errors !== []) {
            throw BundleEnvelope::referenceRefusal($errors, $warnings);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param string $basePath JSONPath-like prefix of the list; the position of a node is appended
     * @param array<string, array<string, mixed>> $schema styleName => schema
     * @param array<string, int> $locales locale => language id of the installed languages
     * @param list<array{path: string, code: string, message: string}> $errors collected errors
     * @param list<array{path: string, code: string, message: string}> $warnings collected warnings
     */
    private function validateNodes(array $sections, string $basePath, array $schema, array $locales, array &$errors, array &$warnings): void
    {
        foreach ($sections as $index => $node) {
            $path = $basePath . '[' . $index . ']';

            foreach (array_keys($node) as $key) {
                if (!in_array($key, self::NODE_KEYS, true)) {
                    $errors[] = $this->problem($path . '.' . $key, 'unknown_key', sprintf("A section node has no key '%s'; it holds %s.", $key, implode(', ', self::NODE_KEYS)));
                }
            }

            $styleName = $node['style_name'] ?? null;
            if (!is_string($styleName) || $styleName === '') {
                $errors[] = $this->problem($path, 'missing_style', "'style_name' is required for every section entry.");
                // Without a style we can't validate properties/texts/children: skip the rest of this node.
                continue;
            }

            if (!isset($schema[$styleName])) {
                $errors[] = $this->problem($path . '.style_name', 'unknown_style', "Style '{$styleName}' is not registered in the CMS.");
                // Keep scanning children & fields: their own errors are still useful to surface.
            }

            $styleSchemaFields = (isset($schema[$styleName]['fields']) && is_array($schema[$styleName]['fields']))
                ? $schema[$styleName]['fields']
                : [];
            $styleFieldNames = [];
            foreach (array_keys($styleSchemaFields) as $position => $schemaFieldName) {
                $styleFieldNames[(string) $schemaFieldName] = $position;
            }
            $knownStyle = isset($schema[$styleName]);

            $properties = $this->validateProperties($node['properties'] ?? null, $path, $styleName, $knownStyle, $styleFieldNames, $errors);
            $this->validateTexts($node['texts'] ?? null, $properties, $path, $styleName, $knownStyle, $styleFieldNames, $locales, $errors, $warnings);

            // A list is checked for shape; its table is created by the import, so the columns are checked when the
            // list is saved afterwards. A form nested inside an entry-form-list is refused before anything is created.
            if (in_array($styleName, StyleNames::LIST_STYLE_NAMES, true)) {
                foreach ($this->listConfigValidator->importProblems($styleName, $properties, $node) as $problem) {
                    $error = $this->problem(
                        $problem['field'] === 'children' ? $path . '.children' : $path . '.properties.' . $problem['field'],
                        $problem['field'] === 'children' ? 'form_inside_list' : 'invalid_list_config',
                        $problem['message'],
                    );
                    if ($problem['field'] === 'children') {
                        $error['reason'] = 'form_inside_list';
                    }
                    $errors[] = $error;
                }
            }

            if (!empty($node['children']) && is_array($node['children'])) {
                /** @var array<int, array<string, mixed>> $childSections */
                $childSections = $node['children'];
                $this->validateNodes($childSections, $path . '.children', $schema, $locales, $errors, $warnings);
            }
        }
    }

    /**
     * @param array<string, int> $styleFieldNames field name => position, the fields of the style
     * @param list<array{path: string, code: string, message: string}> $errors
     * @return array<array-key, mixed> the properties that are a map, empty when the entry is not
     */
    private function validateProperties(mixed $properties, string $path, string $styleName, bool $knownStyle, array $styleFieldNames, array &$errors): array
    {
        if ($properties === null || $properties === []) {
            return [];
        }
        if (!is_array($properties) || array_is_list($properties)) {
            $errors[] = $this->problem($path . '.properties', 'invalid_properties', "'properties' must be an object: field name => value.");

            return [];
        }

        $translatable = $this->translatableFields();
        foreach ($properties as $name => $value) {
            $name = (string) $name;
            $propertyPath = $path . '.properties.' . $name;

            if (!isset($translatable[$name])) {
                $errors[] = $this->problem($propertyPath, 'unknown_field', "Field '{$name}' does not exist.");
                continue;
            }
            if ($knownStyle && !isset($styleFieldNames[$name])) {
                $errors[] = $this->problem($propertyPath, 'invalid_field_for_style', "Field '{$name}' is not valid for style '{$styleName}'.");
                continue;
            }
            if ($translatable[$name]) {
                $errors[] = $this->problem($propertyPath, 'text_in_properties', "Field '{$name}' is a text: it belongs under 'texts', one text per locale.");
                continue;
            }
            $stored = BundlePropertyValue::toStored($value);
            if ($stored === null) {
                $errors[] = $this->problem($propertyPath, 'invalid_property_value', "The value of '{$name}' must be a text, a number, a boolean, a list or an object.");
                continue;
            }

            // A structured property (the options of a select, the columns of a list) is checked for the shape the
            // text store needs: its items have ids and carry no text
            try {
                $this->structureTexts->checkOnSave($name, $stored);
            } catch (ServiceException $e) {
                $code = $e->getData()['code'] ?? null;
                $errors[] = $this->problem($propertyPath, is_string($code) ? $code : StructureTexts::INVALID_STRUCTURE, $e->displayText());
            }

            if ($name === SectionSettings::DATA_CONFIG) {
                foreach ($this->dataConfigValidator->problems($value) as $dataConfigProblem) {
                    $suffix = $dataConfigProblem['path'] === '' ? '' : $dataConfigProblem['path'];
                    $errors[] = $this->problem(
                        $propertyPath . $suffix,
                        $dataConfigProblem['code'],
                        'The data_config of this section cannot be read.',
                    );
                }
            }
        }

        return $properties;
    }

    /**
     * @param array<array-key, mixed> $properties the node's valid properties (an item text names an item of one of them)
     * @param array<string, int> $styleFieldNames
     * @param array<string, int> $locales
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param list<array{path: string, code: string, message: string}> $warnings
     */
    private function validateTexts(
        mixed $texts,
        array $properties,
        string $path,
        string $styleName,
        bool $knownStyle,
        array $styleFieldNames,
        array $locales,
        array &$errors,
        array &$warnings,
    ): void {
        if ($texts === null || $texts === []) {
            return;
        }
        if (!is_array($texts) || array_is_list($texts)) {
            $errors[] = $this->problem($path . '.texts', 'invalid_texts', "'texts' must be an object: text key => locale => text.");

            return;
        }

        $translatable = $this->translatableFields();
        foreach ($texts as $key => $byLocale) {
            $key = (string) $key;
            $keyPath = $path . '.texts.' . $key;

            try {
                TextKey::assertValid($key);
            } catch (ServiceException) {
                $errors[] = $this->problem($keyPath, TextKey::TOO_LONG, "The text key is longer than " . TextKey::MAX_BYTES . ' bytes.');
                continue;
            } catch (\InvalidArgumentException) {
                $errors[] = $this->problem($keyPath, 'invalid_text_key', 'The text key is empty or holds a character a key never holds.');
                continue;
            }

            if (!$this->textKeyIsKnown($key, $properties, $keyPath, $styleName, $knownStyle, $styleFieldNames, $translatable, $errors)) {
                continue;
            }

            if (!is_array($byLocale) || ($byLocale !== [] && array_is_list($byLocale))) {
                $errors[] = $this->problem($keyPath, 'invalid_text_entry', "A text key holds an object: locale => text.");
                continue;
            }
            foreach ($byLocale as $locale => $content) {
                $locale = (string) $locale;
                if (!is_string($content)) {
                    $errors[] = $this->problem($keyPath . '.' . $locale, 'invalid_text', 'A text must be a string.');
                    continue;
                }
                if (!isset($locales[$locale])) {
                    $warnings[] = $this->problem($keyPath . '.' . $locale, 'unknown_locale', "Locale '{$locale}' is not installed; the text is skipped.");
                }
            }
        }
    }

    /**
     * Whether a text key names a text the section can have: a translatable field of the style, or an item text of a
     * structured property whose item the section's properties carry.
     *
     * @param array<array-key, mixed> $properties
     * @param array<string, int> $styleFieldNames
     * @param array<string, bool> $translatable
     * @param list<array{path: string, code: string, message: string}> $errors
     */
    private function textKeyIsKnown(string $key, array $properties, string $keyPath, string $styleName, bool $knownStyle, array $styleFieldNames, array $translatable, array &$errors): bool
    {
        // An item text names its structured property first (`options.a`, `list_controls.status.option.open`)
        $dot = strpos($key, '.');
        $item = $dot === false ? null : substr($key, $dot + 1);
        $field = $dot === false ? $key : substr($key, 0, $dot);

        if (!isset($translatable[$field])) {
            $errors[] = $this->problem($keyPath, 'unknown_field', "Field '{$field}' does not exist.");

            return false;
        }
        if ($knownStyle && !isset($styleFieldNames[$field])) {
            $errors[] = $this->problem($keyPath, 'invalid_field_for_style', "Field '{$field}' is not valid for style '{$styleName}'.");

            return false;
        }

        if ($item === null) {
            if (!$translatable[$field]) {
                $errors[] = $this->problem($keyPath, 'property_in_texts', "Field '{$field}' is a property: it belongs under 'properties', one value for everybody.");

                return false;
            }

            return true;
        }

        if (!isset($this->structureTexts->declarations()[$field])) {
            $errors[] = $this->problem($keyPath, 'unknown_text_key', "Field '{$field}' has no item texts.");

            return false;
        }
        $stored = BundlePropertyValue::toStored($properties[$field] ?? null);
        if ($stored === null || !in_array($key, $this->slotKeys($field, $stored), true)) {
            $errors[] = $this->problem($keyPath, 'unknown_text_key', "The section's '{$field}' has no item for this text.");

            return false;
        }

        return true;
    }

    /**
     * @return list<string> the keys the items of a stored structured property have a text slot for; none for a value of a wrong shape
     */
    private function slotKeys(string $field, string $stored): array
    {
        try {
            return array_column($this->structureTexts->slots($field, $stored, false) ?? [], 'key');
        } catch (ServiceException) {
            return [];
        }
    }

    /**
     * @return array<string, bool> field name => whether it is a translatable text, for every registered field
     */
    private function translatableFields(): array
    {
        if ($this->translatableByField === null) {
            $this->translatableByField = [];
            $rows = $this->entityManager->getConnection()->executeQuery('SELECT name, translatable FROM fields')->fetchAllAssociative();
            foreach ($rows as $row) {
                $this->translatableByField[$this->asString($row['name'])] = $this->asInt($row['translatable']) === 1;
            }
        }

        return $this->translatableByField;
    }

    /**
     * @return array{path: string, code: string, message: string}
     */
    private function problem(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
