<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Frontend;

use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\PropertyStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Projects translated labels for stable user-owned enum codes into entry rows.
 *
 * Persisted data remains code-only. The generated `_..._label(s)` keys exist
 * solely during page hydration and are available to interpolation templates.
 * The labels are the texts of the catalogue's items in the text store (`options.<value>`, see
 * {@see StructureTexts}), along the translation chain; an option with no text shows its code.
 */
final class OptionLabelHydrator
{
    /**
     * style name => language-neutral catalog field + optional multi flag field.
     *
     * @var array<string, array{catalog: string, multiple?: string}>
     */
    private const OPTION_STYLES = [
        'select' => [
            'catalog' => 'options',
            'multiple' => 'is_multiple',
        ],
        'radio' => [
            'catalog' => 'radio_options',
        ],
        'combobox' => [
            'catalog' => 'combobox_options',
            'multiple' => 'web_combobox_multi_select',
        ],
        'segmented-control' => [
            'catalog' => 'segmented_control_data',
        ],
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly TranslationResolver $translationResolver,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
        private readonly PropertyStore $properties,
        private readonly TextStore $texts,
        private readonly StructureTexts $structures,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function hydrate(array $rows, string $tableName, int $languageId): array
    {
        if ($rows === [] || !ctype_digit($tableName)) {
            return $rows;
        }

        $ownerSectionId = (int) ltrim($tableName, '0');
        if ($ownerSectionId <= 0) {
            return $rows;
        }

        $fieldDefinitions = $this->resolveFieldDefinitions($ownerSectionId, $languageId);
        if ($fieldDefinitions === []) {
            return $rows;
        }

        $nameToFieldKey = $this->formFieldKeyResolver->getNameToFieldKey($tableName);

        foreach ($rows as &$row) {
            foreach ($fieldDefinitions as $fieldName => $definition) {
                $storageKey = $nameToFieldKey[$fieldName] ?? $fieldName;
                $valueKey = array_key_exists($storageKey, $row)
                    ? $storageKey
                    : (array_key_exists($fieldName, $row) ? $fieldName : null);
                if ($valueKey === null || !is_scalar($row[$valueKey])) {
                    continue;
                }

                $codes = $this->parseCodes((string) $row[$valueKey]);
                if ($codes === []) {
                    continue;
                }

                $labels = array_map(
                    static fn (string $code): string => $definition['labels'][$code] ?? $code,
                    $codes
                );
                $runtimeKey = '_' . $valueKey . ($definition['multiple'] ? '_labels' : '_label');
                if (array_key_exists($runtimeKey, $row)) {
                    throw new \LogicException(sprintf(
                        'Data row field "%s" collides with reserved runtime option label "%s".',
                        $fieldName,
                        $runtimeKey
                    ));
                }

                $row[$runtimeKey] = $definition['multiple']
                    ? implode(', ', $labels)
                    : $labels[0];
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<string, array<string, string>> field key => code => label
     */
    public function resolveFieldLabelMaps(string $tableName, int $languageId): array
    {
        if (!ctype_digit($tableName)) {
            return [];
        }

        $ownerSectionId = (int) ltrim($tableName, '0');
        if ($ownerSectionId <= 0) {
            return [];
        }

        $fieldDefinitions = $this->resolveFieldDefinitions($ownerSectionId, $languageId);
        $maps = [];
        $nameToFieldKey = $this->formFieldKeyResolver->getNameToFieldKey($tableName);
        foreach ($fieldDefinitions as $fieldName => $definition) {
            $maps[$fieldName] = $definition['labels'];
            if (isset($nameToFieldKey[$fieldName])) {
                $maps[$nameToFieldKey[$fieldName]] = $definition['labels'];
            }
        }

        return $maps;
    }

    /**
     * The fields of a form table whose stored values are option codes (never shortened in a list).
     *
     * @return list<string> input names and immutable field keys
     */
    public function optionFields(string $tableName, int $languageId): array
    {
        if (!ctype_digit($tableName)) {
            return [];
        }

        $ownerSectionId = (int) ltrim($tableName, '0');
        if ($ownerSectionId <= 0) {
            return [];
        }

        $fieldDefinitions = $this->resolveFieldDefinitions($ownerSectionId, $languageId);
        if ($fieldDefinitions === []) {
            return [];
        }

        $fields = [];
        $nameToFieldKey = $this->formFieldKeyResolver->getNameToFieldKey($tableName);
        foreach (array_keys($fieldDefinitions) as $fieldName) {
            $fields[] = $fieldName;
            if (isset($nameToFieldKey[$fieldName])) {
                $fields[] = $nameToFieldKey[$fieldName];
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @return array<string, array{labels: array<string, string>, multiple: bool}>
     */
    private function resolveFieldDefinitions(int $ownerSectionId, int $languageId): array
    {
        // The labels follow the translation chain: the requested language, then the effective default language.
        $chain = $this->translationResolver->chain($languageId);

        // The option sections of the form's section tree
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
WITH RECURSIVE section_tree AS (
    SELECT id FROM sections WHERE id = :owner_section_id
    UNION ALL
    SELECT rel.id_child_section
    FROM rel_sections_hierarchy rel
    JOIN section_tree tree ON tree.id = rel.id_parent_section
)
SELECT s.id AS section_id,
       styles.name AS style_name
FROM section_tree tree
JOIN sections s ON s.id = tree.id
JOIN styles ON styles.id = s.id_styles
WHERE styles.name IN (:style_names)
SQL,
            [
                'owner_section_id' => $ownerSectionId,
                'style_names' => array_keys(self::OPTION_STYLES),
            ],
            [
                'style_names' => ArrayParameterType::STRING,
            ]
        );

        /** @var array<int, string> $styleBySection */
        $styleBySection = [];
        foreach ($rows as $row) {
            $sectionId = is_numeric($row['section_id'] ?? null) ? (int) $row['section_id'] : 0;
            $styleName = is_string($row['style_name'] ?? null) ? $row['style_name'] : '';
            if ($sectionId > 0 && isset(self::OPTION_STYLES[$styleName])) {
                $styleBySection[$sectionId] = $styleName;
            }
        }
        if ($styleBySection === []) {
            return [];
        }

        // The name, the catalogue and the multiple flag are properties; the labels are texts of the catalogue's items
        $fieldNames = ['name'];
        foreach (self::OPTION_STYLES as $style) {
            $fieldNames[] = $style['catalog'];
            if (isset($style['multiple'])) {
                $fieldNames[] = $style['multiple'];
            }
        }
        $sectionIds = array_keys($styleBySection);
        $properties = $this->properties->ofSections($sectionIds, array_values(array_unique($fieldNames)));
        $texts = $this->texts->resolved(TextStore::OWNER_SECTION, $sectionIds, $chain);

        $definitions = [];
        foreach ($styleBySection as $sectionId => $styleName) {
            $style = self::OPTION_STYLES[$styleName];
            $fields = $properties[$sectionId] ?? [];
            $name = $fields['name'] ?? null;
            $catalogRaw = $fields[$style['catalog']] ?? null;
            if ($name === null || trim($name) === '' || $catalogRaw === null) {
                continue;
            }

            $catalog = json_decode($catalogRaw, true);
            if (!is_array($catalog)) {
                continue;
            }

            $labels = [];
            foreach ($catalog as $option) {
                if (!is_array($option) || !isset($option['value']) || !is_scalar($option['value'])) {
                    continue;
                }

                $code = trim((string) $option['value']);
                if ($code === '') {
                    continue;
                }

                // The label is the item's text along the chain; an item with none shows its code
                $key = $this->structures->keyFor($style['catalog'], (string) $option['value'], null);
                $labels[$code] = $texts[$sectionId][$key] ?? $code;
            }
            if ($labels === []) {
                continue;
            }

            $multiple = false;
            if (isset($style['multiple'])) {
                $multipleRaw = $fields[$style['multiple']] ?? null;
                $multiple = in_array(strtolower((string) $multipleRaw), ['1', 'true', 'on'], true);
            }

            $definitions[trim($name)] = [
                'labels' => $labels,
                'multiple' => $multiple,
            ];
        }

        return $definitions;
    }

    /**
     * @return list<string>
     */
    private function parseCodes(string $value): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $code): bool => $code !== ''
        ));
    }
}
