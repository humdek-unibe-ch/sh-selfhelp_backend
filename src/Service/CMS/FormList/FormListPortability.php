<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\FormList;

use App\Entity\Field;
use App\Repository\DataTableRepository;
use App\Service\CMS\Common\StyleNames;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Carries the columns of a list through an export and an import.
 *
 * A list names its columns by the immutable key of the form input
 * (`section_<input id>`). The input ids differ on every install, so a bundle
 * names the columns by the input names instead: the export writes the names, the
 * import looks the keys of the new inputs up again. Which fields name columns
 * and where is {@see FormListColumnReferences}.
 *
 * The column keys also sit in the keys of the columns' texts (`list_columns.<column>.label`), so the texts are
 * mapped the same way: the export writes the input names into the keys, the import writes the new input keys back.
 *
 * Two details keep this honest:
 *  - the form that owns the columns is the form of the list's `data_table`,
 *    otherwise the form inside the list (the rule of {@see FormListGuard});
 *  - a name that is already a key of the form is left alone, so running the
 *    import step twice does the same as running it once.
 *
 * The form inside a list is read from the section hierarchy directly, never
 * from the cached page tree: an import calls this while it is still writing.
 */
class FormListPortability
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DataTableRepository $dataTableRepository,
        private readonly FormFieldKeyResolver $keyResolver,
        private readonly FormListConfigReader $reader,
        private readonly PropertyStore $properties,
        private readonly TextStore $texts,
    ) {
    }

    /**
     * The exported properties of a list with the column keys replaced by input names.
     * Properties are returned unchanged when the form of the list cannot be found
     * (the list is bound to a table of another install).
     *
     * @param array<string, string> $properties exported properties: field name => stored text
     * @return array<string, string>
     */
    public function toPortableProperties(int $listSectionId, array $properties): array
    {
        $touched = array_values(array_intersect(FormListColumnReferences::FIELDS, array_map('strval', array_keys($properties))));
        if ($touched === []) {
            return $properties;
        }

        $ownerId = $this->ownerFormSectionId($listSectionId);
        if ($ownerId === null) {
            return $properties;
        }
        $this->keyResolver->forget((string) $ownerId);
        $keyToName = $this->keyResolver->getFieldKeyToName((string) $ownerId);
        if ($keyToName === []) {
            return $properties;
        }

        $map = static fn (string $key): string => $keyToName[$key] ?? $key;
        foreach ($touched as $name) {
            $rewritten = FormListColumnReferences::rewrite($name, $properties[$name], $map);
            if ($rewritten !== null) {
                $properties[$name] = $rewritten;
            }
        }

        return $properties;
    }

    /**
     * The exported texts of a list with the column keys inside the text keys replaced by input names, the same names
     * {@see self::toPortableProperties()} writes into the columns. Texts are returned unchanged when the form of the
     * list cannot be found.
     *
     * @param array<string, array<string, string>> $texts exported texts: text key => locale => text
     * @return array<string, array<string, string>>
     */
    public function toPortableTexts(int $listSectionId, array $texts): array
    {
        if ($texts === []) {
            return $texts;
        }
        $ownerId = $this->ownerFormSectionId($listSectionId);
        if ($ownerId === null) {
            return $texts;
        }
        $this->keyResolver->forget((string) $ownerId);
        $keyToName = $this->keyResolver->getFieldKeyToName((string) $ownerId);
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
     * Replace the input names in the stored properties of an imported list with the
     * keys of the inputs the import has created. A list whose form cannot be
     * found yet (its table token is not resolved) is left for a later call.
     *
     * @return bool whether a stored property changed
     */
    public function relink(int $listSectionId): bool
    {
        $ownerId = $this->ownerFormSectionId($listSectionId);
        if ($ownerId === null) {
            return false;
        }
        $this->keyResolver->forget((string) $ownerId);
        $nameToKey = $this->keyResolver->getNameToFieldKey((string) $ownerId);
        $keys = $this->keyResolver->getFieldKeyToName((string) $ownerId);
        if ($nameToKey === []) {
            return false;
        }

        $map = static fn (string $name): string => isset($keys[$name]) ? $name : ($nameToKey[$name] ?? $name);

        $changed = $this->relinkTexts($listSectionId, $map);
        $fields = null;
        foreach ($this->properties->ofSections([$listSectionId], FormListColumnReferences::FIELDS)[$listSectionId] ?? [] as $name => $content) {
            $rewritten = FormListColumnReferences::rewrite($name, $content, $map);
            if ($rewritten === null) {
                continue;
            }
            $fields ??= $this->fieldsByName();
            if (isset($fields[$name])) {
                $this->properties->writeSection($listSectionId, (int) $fields[$name]->getId(), $rewritten);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Writes the texts of the columns of an imported list under the keys of the new inputs and removes the ones that
     * carried the names.
     *
     * @param callable(string): string $map
     * @return bool whether a text key changed
     */
    private function relinkTexts(int $listSectionId, callable $map): bool
    {
        $changed = false;
        $texts = $this->texts->all(TextStore::OWNER_SECTION, [$listSectionId], null, null, FormListColumnReferences::FIELD_COLUMNS . '.')[$listSectionId] ?? [];
        foreach ($texts as $key => $byLanguage) {
            $rekeyed = self::rekeyed((string) $key, $map);
            if ($rekeyed === $key) {
                continue;
            }
            foreach ($byLanguage as $languageId => $content) {
                $this->texts->write(TextStore::OWNER_SECTION, $listSectionId, $rekeyed, (int) $languageId, $content);
            }
            $this->texts->delete(TextStore::OWNER_SECTION, $listSectionId, (string) $key);
            $changed = true;
        }

        return $changed;
    }

    /**
     * The key of a column text with the column passed through `$map`; any other key stays as it is.
     *
     * @param callable(string): string $map
     */
    private static function rekeyed(string $key, callable $map): string
    {
        $parts = TextKey::parseItem($key);
        if ($parts === null || $parts['property'] !== FormListColumnReferences::FIELD_COLUMNS) {
            return $key;
        }
        $column = $map($parts['itemId']);

        return $column === $parts['itemId'] ? $key : TextKey::item($parts['property'], $column, $parts['member']);
    }

    /**
     * The form section whose inputs are the columns of the list: the owner of the
     * table named by `data_table`, otherwise the list itself. Null when
     * `data_table` is not (yet) a table id of this install.
     */
    private function ownerFormSectionId(int $listSectionId): ?int
    {
        $boundTable = trim($this->reader->rawFields($listSectionId)['data_table'][PropertyStore::NO_LANGUAGE] ?? '');
        if ($boundTable !== '') {
            if (!ctype_digit($boundTable)) {
                return null; // an owner token that is not resolved yet
            }
            $table = $this->dataTableRepository->find((int) $boundTable);

            return $table !== null && ctype_digit((string) $table->getName()) ? (int) $table->getName() : null;
        }

        return FormListLayout::formSectionIdOf(StyleNames::STYLE_ENTRY_FORM_LIST, $listSectionId);
    }

    /**
     * @return array<string, Field> the fields that name columns, by field name
     */
    private function fieldsByName(): array
    {
        $byName = [];
        foreach ($this->entityManager->getRepository(Field::class)->findBy(['name' => FormListColumnReferences::FIELDS]) as $field) {
            $byName[(string) $field->getName()] = $field;
        }

        return $byName;
    }
}