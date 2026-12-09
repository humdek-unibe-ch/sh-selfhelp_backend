<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PagesFieldsTranslation;
use App\Entity\PagesSection;
use App\Entity\Section;
use App\Entity\SectionsFieldsTranslation;
use App\Entity\SectionsHierarchy;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Repository\SectionRepository;
use App\Repository\StyleRepository;
use App\Service\CMS\Common\SectionUtilityService;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormList\FormListConfigValidator;
use App\Service\CMS\FormList\FormListPortability;
use App\Service\CMS\PageSectionsReader;
use App\Service\CMS\Translation\TranslatableWriteGuard;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates a section import payload before anything is written (task 2026-12-08-architecture-cleanup part 9).
 */
class SectionImportValidator extends BaseService
{
    /** @var array<string, bool> */
    private array $displayFieldMemo = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StyleSchemaService $styleSchemaService,
        private readonly SectionTableBindingGuard $tableBindingGuard,
        private readonly FormListConfigValidator $listConfigValidator,
    ) {
    }

    /**
     * F07: walk the import tree and refuse it when any section binds a data
     * table the importing user's role cannot read, either through a
     * table-binding field or through `global_fields.data_config`, or (C8) a
     * plugin resource they hold no view grant on. Runs before anything is
     * written, so a refused import leaves the page untouched.
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @throws ServiceException HTTP 403 when a section binds an unreadable table or a plugin resource that is not bindable
     */
    public function assertImportBindingsAllowed(array $sectionsData): void
    {
        foreach ($sectionsData as $sectionData) {
            $globalFields = $sectionData['global_fields'] ?? null;
            if (is_array($globalFields) && isset($globalFields['data_config'])) {
                $this->tableBindingGuard->assertDataConfigBindable($this->asStringOrNull($globalFields['data_config']));
            }

            $fields = $sectionData['fields'] ?? null;
            if (is_array($fields)) {
                $this->tableBindingGuard->assertImportedFieldsBindable($fields, $this->asString($sectionData['style_name'] ?? ''));
            }

            $children = $sectionData['children'] ?? null;
            if (is_array($children) && $children !== []) {
                /** @var array<int, array<string, mixed>> $children */
                $this->assertImportBindingsAllowed($children);
            }
        }
    }

    /**
     * Two-phase pre-validation entry point.
     *
     * Walks the entire import payload, collects EVERY issue into an
     * array, and throws a single ServiceException (HTTP 422) when any
     * issue is found — so the FE can display all errors at once.
     *
     * Detected issues:
     *  - unknown style_name
     *  - field that doesn't exist in the `fields` table
     *  - field that isn't part of the `rel_fields_styles` mapping for the section's style
     *  - unknown locale (no row in `languages.locale`)
     *  - missing `style_name` (required)
     *
     * @param array<int, array<string, mixed>> $sectionsData Import tree as received by the controller
     * @throws ServiceException HTTP 422 with `errors` array in ServiceException::getData()
     */
    public function assertImportPayloadIsValid(array $sectionsData): void
    {
        $schema = $this->styleSchemaService->getSchema();
        $allFieldNames = $this->getAllFieldNamesMap();
        $allLocales = $this->getAllLocalesMap();

        $errors = [];
        $this->validateSectionsRecursive($sectionsData, '$', $schema, $allFieldNames, $allLocales, $errors);

        // C10: translatable text under the language-independent locale is refused first, listing the items.
        $independent = array_values(array_filter($errors, static fn (array $error): bool => ($error['type'] ?? null) === TranslatableWriteGuard::CODE));
        if ($independent !== []) {
            throw TranslatableWriteGuard::refusal('section import', ['errors' => $independent]);
        }

        if (!empty($errors)) {
            throw new ServiceException(
                'Import validation failed. See `data.errors[]` for per-node details.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
                ['errors' => $errors]
            );
        }
    }

    /**
     * @param array<int, array<string, mixed>> $sections
     * @param string $path JSONPath-like prefix used to describe error locations
     * @param array<string, array<string, mixed>> $schema styleName => schema
     * @param array<string, bool> $allFieldNames fast fieldName existence map
     * @param array<string, bool> $allLocales fast locale existence map
     * @param array<int, array<string, string>> &$errors collected errors
     */
    private function validateSectionsRecursive(
        array $sections,
        string $path,
        array $schema,
        array $allFieldNames,
        array $allLocales,
        array &$errors
    ): void {
        foreach ($sections as $index => $sectionData) {
            $sectionPath = $path . '.sections[' . $index . ']';

            $styleName = $sectionData['style_name'] ?? null;
            if (!is_string($styleName) || $styleName === '') {
                $errors[] = [
                    'path' => $sectionPath,
                    'type' => 'missing_style',
                    'detail' => "'style_name' is required for every section entry.",
                ];
                // Without a style we can't validate fields/children — skip the rest of this node.
                continue;
            }

            if (!isset($schema[$styleName])) {
                $errors[] = [
                    'path' => $sectionPath . '.style_name',
                    'type' => 'unknown_style',
                    'detail' => "Style '{$styleName}' is not registered in the CMS.",
                ];
                // Keep scanning children & fields: their own errors are still useful to surface.
            }

            $styleSchemaFields = (isset($schema[$styleName]['fields']) && is_array($schema[$styleName]['fields']))
                ? $schema[$styleName]['fields']
                : [];
            $styleFieldNames = array_flip(array_keys($styleSchemaFields));

            // Validate fields
            $fields = $sectionData['fields'] ?? [];
            if (is_array($fields)) {
                foreach ($fields as $fieldName => $localeData) {
                    $fieldPath = $sectionPath . '.fields.' . $fieldName;

                    if (!isset($allFieldNames[$fieldName])) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'unknown_field',
                            'detail' => "Field '{$fieldName}' does not exist.",
                        ];
                        continue;
                    }

                    if (isset($schema[$styleName]) && !isset($styleFieldNames[$fieldName])) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'invalid_field_for_style',
                            'detail' => "Field '{$fieldName}' is not valid for style '{$styleName}'.",
                        ];
                        continue;
                    }

                    if (!is_array($localeData)) {
                        $errors[] = [
                            'path' => $fieldPath,
                            'type' => 'invalid_field_shape',
                            'detail' => "Field '{$fieldName}' must be an object keyed by locale.",
                        ];
                        continue;
                    }

                    foreach ($localeData as $locale => $translation) {
                        if (!is_string($locale) || $locale === '' || !isset($allLocales[$locale])) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . (is_string($locale) ? $locale : '?'),
                                'type' => 'unknown_locale',
                                'detail' => "Locale '" . (is_string($locale) ? $locale : '?') . "' is not registered.",
                            ];
                            continue;
                        }

                        if (!is_array($translation) || !is_string($translation['content'] ?? null)) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . $locale,
                                'type' => 'missing_content',
                                'detail' => "Translation entry must include a 'content' text.",
                            ];
                        } else {
                            // A translation entry holds `content` and nothing else (the retired `meta` is refused like any other key).
                            foreach (array_keys($translation) as $key) {
                                if ($key !== 'content') {
                                    $errors[] = [
                                        'path' => $fieldPath . '.' . $locale . '.' . $key,
                                        'type' => 'unknown_key',
                                        'detail' => "'{$key}' is not a key of a translation entry; an entry holds 'content' only.",
                                    ];
                                }
                            }
                        }

                        // C10: the text of a translatable field belongs to a real language, never to locale `all`.
                        if (
                            $locale === Language::INDEPENDENT_LOCALE
                            && is_array($translation)
                            && $this->isDisplayField((string) $fieldName)
                            && TranslatableWriteGuard::refuses(Language::INDEPENDENT_ID, $this->asString($translation['content'] ?? ''))
                        ) {
                            $errors[] = [
                                'path' => $fieldPath . '.' . $locale,
                                'type' => TranslatableWriteGuard::CODE,
                                'detail' => "Field '{$fieldName}' is translatable: its text belongs to a real language, not to the language-independent locale '{$locale}'.",
                            ];
                        }
                    }
                }
            }

            // A list is checked for shape; its table is created by the import, so the
            // columns are checked when the list is saved afterwards. A form nested
            // inside an entry-form-list is refused before anything is created.
            if (is_array($fields) && in_array($styleName, StyleNames::LIST_STYLE_NAMES, true)) {
                foreach ($this->listConfigValidator->importProblems($styleName, $fields, $sectionData) as $problem) {
                    $error = [
                        'path' => $problem['field'] === 'children'
                            ? $sectionPath . '.children'
                            : $sectionPath . '.fields.' . $problem['field'],
                        'type' => $problem['field'] === 'children' ? 'form_inside_list' : 'invalid_list_config',
                        'detail' => $problem['message'],
                    ];
                    if ($problem['field'] === 'children') {
                        $error['reason'] = 'form_inside_list';
                    }
                    $errors[] = $error;
                }
            }

            // Recurse into children
            if (!empty($sectionData['children']) && is_array($sectionData['children'])) {
                /** @var array<int, array<string, mixed>> $childSections */
                $childSections = $sectionData['children'];
                $this->validateSectionsRecursive(
                    $childSections,
                    $sectionPath,
                    $schema,
                    $allFieldNames,
                    $allLocales,
                    $errors
                );
            }
        }
    }

    /** Whether the field carries text a person reads in a language (`fields.display = 1`), as against a property. */
    private function isDisplayField(string $fieldName): bool
    {
        if (!array_key_exists($fieldName, $this->displayFieldMemo)) {
            $display = $this->entityManager->getConnection()->fetchOne('SELECT display FROM fields WHERE name = :name', ['name' => $fieldName]);
            $this->displayFieldMemo[$fieldName] = $display !== false && (int) (is_numeric($display) ? $display : 0) === 1;
        }

        return $this->displayFieldMemo[$fieldName];
    }

    /**
     * Fast existence map for every registered field name (loaded once per request).
     *
     * @return array<string, bool>
     */
    private function getAllFieldNamesMap(): array
    {
        $conn = $this->entityManager->getConnection();
        $rows = $conn->executeQuery('SELECT name FROM fields')->fetchAllAssociative();
        $map = [];
        foreach ($rows as $row) {
            $map[$this->asString($row['name'])] = true;
        }
        return $map;
    }

    /**
     * Fast existence map for every registered locale (loaded once per request).
     *
     * @return array<string, bool>
     */
    private function getAllLocalesMap(): array
    {
        $conn = $this->entityManager->getConnection();
        $rows = $conn->executeQuery('SELECT locale FROM languages')->fetchAllAssociative();
        $map = [];
        foreach ($rows as $row) {
            $map[$this->asString($row['locale'])] = true;
        }
        return $map;
    }

}
