<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Entity\Field;
use App\Repository\DataTableRepository;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Carries the columns of an entry table through an export and an import, the way {@see FormListPortability} does for
 * a list.
 *
 * An entry table shows the columns its `fields_map` names: a JSON list of form input keys (`section_<input id>`) and
 * the row fields `record_id` and `entry_date`. The header of a column is a text of that key (`fields_map.<key>`, see
 * {@see \App\Service\Text\StructureTexts}). The input ids differ on every install, so a bundle names the columns by
 * the input names instead, in the list and in the keys of the header texts: the export writes the names, the import
 * looks the keys of the new inputs up again. Running the import step twice does the same as running it once, because
 * a name that is already a key of the form is left alone.
 *
 * The form that owns the columns is the form of the entry table's `data_table`. The form is read from the stored
 * properties, never from the cached page tree: an import calls this while it is still writing.
 */
class EntryTablePortability
{
    /** The property that lists the columns. */
    public const FIELD = 'fields_map';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableRepository $dataTableRepository,
        private readonly FormFieldKeyResolver $keyResolver,
        private readonly PropertyStore $properties,
        private readonly TextStore $texts,
    ) {
    }

    /**
     * The exported properties of an entry table with the column keys replaced by input names. Returned unchanged when
     * the form of the table cannot be found (the table is bound to a table of another install).
     *
     * @param array<string, string> $properties exported properties: field name => stored text
     * @return array<string, string>
     */
    public function toPortableProperties(array $properties): array
    {
        if (!isset($properties[self::FIELD])) {
            return $properties;
        }
        $keyToName = $this->keyToName($properties['data_table'] ?? null);
        if ($keyToName === []) {
            return $properties;
        }

        $rewritten = self::rewrite($properties[self::FIELD], static fn (string $key): string => $keyToName[$key] ?? $key);
        if ($rewritten !== null) {
            $properties[self::FIELD] = $rewritten;
        }

        return $properties;
    }

    /**
     * The exported texts of an entry table with the column keys inside the text keys replaced by the same input names.
     *
     * @param array<string, string> $properties exported properties of the entry table (it names the table)
     * @param array<string, array<string, string>> $texts exported texts: text key => locale => text
     * @return array<string, array<string, string>>
     */
    public function toPortableTexts(array $properties, array $texts): array
    {
        $keyToName = $texts === [] ? [] : $this->keyToName($properties['data_table'] ?? null);
        if ($keyToName === []) {
            return $texts;
        }

        $portable = [];
        foreach ($texts as $key => $byLocale) {
            $portable[self::rekeyed((string) $key, static fn (string $column): string => $keyToName[$column] ?? $column)] = $byLocale;
        }

        return $portable;
    }

    /**
     * Replace the input names in the stored `fields_map` of an imported entry table, and in the keys of its header
     * texts, with the keys of the inputs the import has created. An entry table whose form cannot be found yet is left
     * for a later call.
     *
     * @return bool whether a stored property or a text key changed
     */
    public function relink(int $sectionId): bool
    {
        $stored = $this->properties->ofSections([$sectionId], [self::FIELD, 'data_table'])[$sectionId] ?? [];
        $ownerId = $this->ownerFormId($stored['data_table'] ?? null);
        if ($ownerId === null) {
            return false;
        }
        $this->keyResolver->forget($ownerId);
        $nameToKey = $this->keyResolver->getNameToFieldKey($ownerId);
        $keys = $this->keyResolver->getFieldKeyToName($ownerId);
        if ($nameToKey === []) {
            return false;
        }

        $map = static fn (string $name): string => isset($keys[$name]) ? $name : ($nameToKey[$name] ?? $name);

        $changed = $this->relinkTexts($sectionId, $map);
        $rewritten = isset($stored[self::FIELD]) ? self::rewrite($stored[self::FIELD], $map) : null;
        if ($rewritten !== null) {
            $field = $this->entityManager->getRepository(Field::class)->findOneBy(['name' => self::FIELD]);
            if ($field instanceof Field) {
                $this->properties->writeSection($sectionId, (int) $field->getId(), $rewritten);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * `fields_map` with every column passed through `$map`; null when nothing changes or the value is no list of
     * names.
     *
     * @param callable(string): string $map
     */
    private static function rewrite(string $json, callable $map): ?string
    {
        try {
            $columns = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($columns) || !array_is_list($columns)) {
            return null;
        }

        $changed = false;
        $mapped = [];
        foreach ($columns as $column) {
            if (!is_string($column)) {
                $mapped[] = $column;
                continue;
            }
            $new = $map($column);
            $changed = $changed || $new !== $column;
            $mapped[] = $new;
        }
        if (!$changed) {
            return null;
        }
        $encoded = json_encode($mapped, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }

    /**
     * Writes the header texts of an imported entry table under the keys of the new inputs and removes the ones that
     * carried the names.
     *
     * @param callable(string): string $map
     * @return bool whether a text key changed
     */
    private function relinkTexts(int $sectionId, callable $map): bool
    {
        $changed = false;
        $texts = $this->texts->all(TextStore::OWNER_SECTION, [$sectionId], null, null, self::FIELD . '.')[$sectionId] ?? [];
        foreach ($texts as $key => $byLanguage) {
            $rekeyed = self::rekeyed((string) $key, $map);
            if ($rekeyed === $key) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                $this->texts->write(TextStore::OWNER_SECTION, $sectionId, $rekeyed, (int) $languageId, $content);
            }
            $this->texts->delete(TextStore::OWNER_SECTION, $sectionId, (string) $key);
            $changed = true;
        }

        return $changed;
    }

    /**
     * The key of a header text with the column passed through `$map`; any other key stays as it is.
     *
     * @param callable(string): string $map
     */
    private static function rekeyed(string $key, callable $map): string
    {
        $parts = TextKey::parseItem($key);
        if ($parts === null || $parts['property'] !== self::FIELD) {
            return $key;
        }
        $column = $map($parts['itemId']);

        return $column === $parts['itemId'] ? $key : TextKey::item($parts['property'], $column, $parts['member']);
    }

    /**
     * Input key => input name of the form that owns the table of the entry table, empty when there is none.
     *
     * @return array<string, string>
     */
    private function keyToName(?string $dataTable): array
    {
        $ownerId = $this->ownerFormId($dataTable);
        if ($ownerId === null) {
            return [];
        }
        $this->keyResolver->forget($ownerId);

        return $this->keyResolver->getFieldKeyToName($ownerId);
    }

    /**
     * The form section that owns the table (a table is named by the id of its form), as the name the resolver reads.
     * Null when `data_table` is not (yet) a table id of this install.
     */
    private function ownerFormId(?string $dataTable): ?string
    {
        $id = trim((string) $dataTable);
        if ($id === '' || !ctype_digit($id)) {
            return null;
        }
        $name = $this->dataTableRepository->find((int) $id)?->getName();

        return $name !== null && ctype_digit((string) $name) ? (string) $name : null;
    }
}
