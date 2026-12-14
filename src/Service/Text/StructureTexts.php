<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Text;

use App\Exception\ServiceException;
use App\Repository\FieldRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The texts inside a structured property: the label of a select option, the header of a list column, the label of a
 * list control and of its choices, the label and confirm text of a quick action, the label of a slider mark, the
 * header of an entry table column, the "not found" text of a data source field.
 *
 * A structured property is JSON stored once for everybody (`options`, `list_columns`, `data_config`); the words a person
 * reads in it are texts in a language and live in the text store, under keys that name the item. A field says where
 * its texts are in its config, `fields.config.text_keys`, a list of declarations:
 *
 * `{"items": "[*]", "id": "value", "texts": ["label"]}`
 *
 * - `items` is the path to the items (`[*]` = every member of the list, `name` = a member of an object);
 * - `id` is the member that names an item and keeps its meaning for as long as the item exists (an option's `value`
 *   is the code in participant records; a list column's `field` names the input it shows); `.` = the item is a plain
 *   value that names itself (the field keys of `fields_map`);
 * - `texts` are the members of an item that are texts. The first one is stored under `<property>.<id>`, every other one
 *   under `<property>.<id>.<member>`; with `"named": true` every one carries its member. The id is percent-encoded
 *   ({@see TextKey::segment()});
 * - `children` (optional) are items inside an item, each `{"items", "id", "texts", "segment", "named"?}` with `items`
 *   relative to the parent item: their keys are `<property>.<parent id>.<segment>.<child id>[.<member>]` (the choices
 *   of a list control, `list_controls.<id>.option.<value>`; the fields of a data source entry,
 *   `data_config.<scope>.fields.<field_holder>.not_found_text`). A declaration with children may have no texts of its own.
 *
 * This class is the one place that knows the form. It refuses a text inside the stored property on save (`400
 * text_in_structure`: the text goes to the store), says which keys the items have so a save can prune the texts of
 * items that are gone (an item whose id changed is a new item; the server never guesses a rename), and fills the resolved
 * texts back into the items when a page is served. A plain-value item cannot hold its text: its texts are filled into
 * `structure_labels.<property>.<id>` of the node, for the reader that draws them. It reads and writes no texts itself: the
 * caller passes them in.
 *
 * @phpstan-type ChildDeclaration array{items: string, id: string, texts: list<string>, segment: string, named: bool}
 * @phpstan-type Declaration array{items: string, id: string, texts: list<string>, named: bool, children: list<ChildDeclaration>}
 * @phpstan-type Slot array{id: string, child: string|null, part: string|null, key: string}
 */
final class StructureTexts implements ResetInterface
{
    /** @var array<string, list<Declaration>>|null */
    private ?array $declarations = null;

    /** The answer code of a text member found inside the stored property. */
    public const TEXT_IN_STRUCTURE = 'text_in_structure';

    /** The answer code of a structured property that is not a list of the declared shape. */
    public const INVALID_STRUCTURE = 'invalid_structure';

    /** The answer code of an item without an id. */
    public const ITEM_ID_MISSING = 'structure_item_id_missing';

    /** The answer code of two items with the same id. */
    public const ITEM_ID_DUPLICATE = 'structure_item_id_duplicate';

    /** The `id` of a declaration whose items are plain values that name themselves. */
    public const SELF_ID = '.';

    /** Where the texts of plain-value items are filled into a node: `structure_labels.<property>.<id>`. */
    public const LABELS_MEMBER = 'structure_labels';

    public function __construct(
        private readonly FieldRepository $fields,
    ) {
    }

    /**
     * The declarations of every structured property, by field name.
     *
     * @return array<string, list<Declaration>>
     */
    public function declarations(): array
    {
        if ($this->declarations === null) {
            $declarations = [];
            foreach ($this->fields->fetchTextKeyDeclarations() as $fieldName => $declared) {
                $declarations[$fieldName] = self::normalize($fieldName, $declared);
            }
            $this->declarations = $declarations;
        }

        return $this->declarations;
    }

    /** The declarations are read once per request; a long-running process starts over for the next one. */
    public function reset(): void
    {
        $this->declarations = null;
    }

    /**
     * The keys the items of a stored property have a text slot for, after checking the stored value: a text member inside
     * the property is refused, every item has an id, no id is used twice.
     *
     * @return list<string>|null every key the items can have a text under; null when the field is not structured
     *
     * @throws ServiceException 400 `text_in_structure`, `invalid_structure`, `structure_item_id_missing`, `structure_item_id_duplicate`, `text_key_too_long`
     */
    public function checkOnSave(string $fieldName, string $json): ?array
    {
        $slots = $this->slots($fieldName, $json);

        return $slots === null ? null : array_column($slots, 'key');
    }

    /**
     * The places for a text a stored property has: one per text member of every item (and of every child item), in the
     * order of the items. The stored value is checked as {@see self::checkOnSave()} does; a reader that must not fail on
     * a value already stored passes `$strict = false` and gets the slots of the items that have an id.
     *
     * @return list<Slot>|null null when the field is not structured; `child` is the id of a child item (null for a top
     *         item); `part` is null for the first (main) text member of an unnamed declaration
     *
     * @throws ServiceException 400 `text_in_structure`, `invalid_structure`, `structure_item_id_missing`, `structure_item_id_duplicate`, `text_key_too_long` (strict only)
     */
    public function slots(string $fieldName, string $json, bool $strict = true): ?array
    {
        $declared = $this->declarations()[$fieldName] ?? [];
        if ($declared === []) {
            return null;
        }
        if (!$strict) {
            $decoded = trim($json) === '' ? [] : json_decode($json, true);
            if (!is_array($decoded)) {
                return [];
            }
            $structure = $decoded;
        } else {
            $structure = $this->decode($fieldName, $json);
        }

        $slots = [];
        foreach ($declared as $declaration) {
            $seen = [];
            foreach ($this->itemsOf($structure, $declaration['items']) as $item) {
                $id = $this->checkedId($fieldName, $item, $declaration['id'], $declaration['texts'], $seen, $strict);
                if ($id === null) {
                    continue;
                }
                foreach ($declaration['texts'] as $position => $member) {
                    $slots[] = $this->slot($fieldName, $id, null, $declaration['texts'], $position, $declaration['named'], null, $strict);
                }
                if (!is_array($item)) {
                    continue;
                }
                foreach ($declaration['children'] as $child) {
                    $seenChildren = [];
                    foreach ($this->itemsOf($item, $child['items']) as $childItem) {
                        $childId = $this->checkedId($fieldName, $childItem, $child['id'], $child['texts'], $seenChildren, $strict);
                        if ($childId === null) {
                            continue;
                        }
                        foreach ($child['texts'] as $position => $member) {
                            $slots[] = $this->slot($fieldName, $id, $childId, $child['texts'], $position, $child['named'], $child['segment'], $strict);
                        }
                    }
                }
            }
        }

        return $slots;
    }

    /**
     * The key of the text of an item (or of a child item), for a write that names the item: the item id, the child id
     * (null for the item itself) and the member (null = the first one).
     *
     * @throws ServiceException 400 `text_item_unknown` (the field is not structured, or the member is not a text of
     *         the item), `structure_item_id_missing`
     */
    public function keyFor(string $fieldName, string $itemId, ?string $part, ?string $childId = null): string
    {
        $declaration = $this->declarations()[$fieldName][0] ?? null;
        if ($declaration === null) {
            throw new ServiceException('text_item_unknown', Response::HTTP_BAD_REQUEST, ['code' => 'text_item_unknown', 'field' => $fieldName]);
        }
        if ($itemId === '' || $childId === '') {
            throw new ServiceException(self::ITEM_ID_MISSING, Response::HTTP_BAD_REQUEST, ['code' => self::ITEM_ID_MISSING, 'field' => $fieldName]);
        }

        $child = $childId === null ? null : ($declaration['children'][0] ?? null);
        if ($childId !== null && $child === null) {
            throw new ServiceException('text_item_unknown', Response::HTTP_BAD_REQUEST, ['code' => 'text_item_unknown', 'field' => $fieldName, 'child' => $childId]);
        }
        $texts = $child === null ? $declaration['texts'] : $child['texts'];
        $named = $child === null ? $declaration['named'] : $child['named'];
        $position = $part === null ? 0 : array_search($part, $texts, true);
        if ($position === false || !isset($texts[$position])) {
            throw new ServiceException('text_item_unknown', Response::HTTP_BAD_REQUEST, ['code' => 'text_item_unknown', 'field' => $fieldName, 'part' => $part]);
        }

        return self::keyOf($fieldName, $itemId, $childId, $child['segment'] ?? null, $texts, $position, $named);
    }

    /**
     * The parts of the key of a structure text, read with the declarations (the reverse of {@see self::keyFor()}): the
     * property, the id of the item, the id of the child item (null for the item itself) and the member as a save names
     * it (null = the first, unnamed one). A key that is not exactly the key such a text has (another segment, a member
     * the declaration does not name, an id that is not encoded the way {@see TextKey::segment()} writes it) is no
     * structure text: null.
     *
     * @return array{property: string, itemId: string, childId: string|null, part: string|null}|null
     */
    public function parseKey(string $key): ?array
    {
        $parts = explode('.', $key);
        $count = count($parts);
        if ($count < 2 || $count > 5 || in_array('', $parts, true) || !isset($this->declarations()[$parts[0]])) {
            return null;
        }

        $itemId = rawurldecode($parts[1]);
        $childId = $count >= 4 ? rawurldecode($parts[3]) : null;
        $part = match ($count) {
            3 => rawurldecode($parts[2]),
            5 => rawurldecode($parts[4]),
            default => null,
        };

        try {
            $rebuilt = $this->keyFor($parts[0], $itemId, $part, $childId);
        } catch (ServiceException) {
            return null;
        }

        return $rebuilt === $key ? ['property' => $parts[0], 'itemId' => $itemId, 'childId' => $childId, 'part' => $part] : null;
    }

    /**
     * Fill the resolved texts of a node's structured properties into their items (a text missing in every language of
     * the chain is left out of the item). The property is a `{content}` field or a plain string (a section setting such
     * as `data_config`); the texts of plain-value items go to `structure_labels.<property>.<id>`.
     *
     * @param array<string, mixed> $node a section of the page payload
     * @param array<string, string> $texts key => resolved text
     */
    public function fill(array &$node, array $texts): void
    {
        foreach ($this->declarations() as $fieldName => $declared) {
            $value = $node[$fieldName] ?? null;
            $wrapped = is_array($value);
            $json = $wrapped ? ($value['content'] ?? null) : $value;
            if (!is_string($json) || trim($json) === '') {
                continue;
            }
            $structure = json_decode($json, true);
            if (!is_array($structure)) {
                continue;
            }

            foreach ($declared as $declaration) {
                $found = [];
                $this->collect($structure, self::tokens($declaration['items']), $found);
                foreach ($found as &$item) {
                    $id = self::rawId($item, $declaration['id']);
                    if ($id === null) {
                        continue;
                    }
                    if ($declaration['id'] === self::SELF_ID) {
                        // A plain value cannot hold its text: the reader of the node finds it beside the property
                        $key = self::keyOf($fieldName, $id, null, null, $declaration['texts'], 0, $declaration['named']);
                        if (isset($texts[$key])) {
                            $labels = is_array($node[self::LABELS_MEMBER] ?? null) ? $node[self::LABELS_MEMBER] : [];
                            $ofField = is_array($labels[$fieldName] ?? null) ? $labels[$fieldName] : [];
                            $ofField[$id] = $texts[$key];
                            $labels[$fieldName] = $ofField;
                            $node[self::LABELS_MEMBER] = $labels;
                        }
                        continue;
                    }
                    if (!is_array($item)) {
                        continue;
                    }
                    $this->fillItem($item, $fieldName, $id, null, null, $declaration['texts'], $declaration['named'], $texts);
                    foreach ($declaration['children'] as $child) {
                        $children = [];
                        $this->collect($item, self::tokens($child['items']), $children);
                        foreach ($children as &$childItem) {
                            $childId = self::rawId($childItem, $child['id']);
                            if ($childId !== null && is_array($childItem)) {
                                $this->fillItem($childItem, $fieldName, $id, $childId, $child['segment'], $child['texts'], $child['named'], $texts);
                            }
                        }
                        unset($childItem);
                    }
                }
                unset($item);
            }

            $encoded = json_encode($structure, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($wrapped) {
                $value['content'] = $encoded;
                $node[$fieldName] = $value;
            } else {
                $node[$fieldName] = $encoded;
            }
        }
    }

    /**
     * @param array<mixed> $item
     * @param list<string> $members
     * @param array<string, string> $texts
     */
    private function fillItem(array &$item, string $fieldName, string $id, ?string $childId, ?string $segment, array $members, bool $named, array $texts): void
    {
        foreach ($members as $position => $member) {
            $key = self::keyOf($fieldName, $id, $childId, $segment, $members, $position, $named);
            if (isset($texts[$key])) {
                $item[$member] = $texts[$key];
            } else {
                unset($item[$member]);
            }
        }
    }

    /**
     * The id of an item, checked on a strict read (no text member inside, an id, no id twice); null when a lenient read
     * skips the item.
     *
     * @param list<string> $members
     * @param array<string, true> $seen
     * @throws ServiceException 400 `text_in_structure`, `structure_item_id_missing`, `structure_item_id_duplicate`
     */
    private function checkedId(string $fieldName, mixed $item, string $idMember, array $members, array &$seen, bool $strict): ?string
    {
        $id = self::rawId($item, $idMember);
        if (!$strict) {
            if ($id === null || isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;

            return $id;
        }

        // A text member inside an item; for a plain-value item, an object in its place that carries the text
        if (is_array($item)) {
            foreach ($members as $member) {
                if (array_key_exists($member, $item)) {
                    throw new ServiceException(
                        self::TEXT_IN_STRUCTURE,
                        Response::HTTP_BAD_REQUEST,
                        ['code' => self::TEXT_IN_STRUCTURE, 'field' => $fieldName, 'member' => $member],
                    );
                }
            }
        }
        if ($id === null) {
            throw new ServiceException(
                self::ITEM_ID_MISSING,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::ITEM_ID_MISSING, 'field' => $fieldName, 'member' => $idMember],
            );
        }
        if (isset($seen[$id])) {
            throw new ServiceException(
                self::ITEM_ID_DUPLICATE,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::ITEM_ID_DUPLICATE, 'field' => $fieldName, 'id' => $id],
            );
        }
        $seen[$id] = true;

        return $id;
    }

    /**
     * @param list<string> $members
     * @return Slot
     * @throws ServiceException 400 `text_key_too_long` (strict only)
     */
    private function slot(string $fieldName, string $id, ?string $childId, array $members, int $position, bool $named, ?string $segment, bool $strict): array
    {
        $key = self::keyOf($fieldName, $id, $childId, $segment, $members, $position, $named);
        if ($strict) {
            // An item whose key does not fit the column could never have a text: the save is refused, never cut
            TextKey::assertValid($key);
        }

        return [
            'id' => $id,
            'child' => $childId,
            'part' => $position === 0 && !$named ? null : $members[$position],
            'key' => $key,
        ];
    }

    /**
     * `<property>.<id>[.<member>]`, or for a child `<property>.<id>.<segment>.<child id>[.<member>]`.
     *
     * @param list<string> $members
     */
    private static function keyOf(string $fieldName, string $itemId, ?string $childId, ?string $segment, array $members, int $position, bool $named): string
    {
        $member = $position === 0 && !$named ? null : ($members[$position] ?? null);
        if ($childId === null) {
            return TextKey::item($fieldName, $itemId, $member);
        }

        return TextKey::item($fieldName, $itemId) . '.' . TextKey::segment((string) $segment) . '.'
            . TextKey::segment($childId) . ($member === null ? '' : '.' . TextKey::segment($member));
    }

    /** The id of an item: a scalar member, or the item itself for {@see self::SELF_ID}; null when there is none. */
    private static function rawId(mixed $item, string $idMember): ?string
    {
        $id = $idMember === self::SELF_ID ? $item : (is_array($item) ? ($item[$idMember] ?? null) : null);
        if (!is_scalar($id) || is_bool($id) || trim((string) $id) === '') {
            return null;
        }

        return (string) $id;
    }

    /**
     * The items a path points at, as copies.
     *
     * @param array<mixed> $structure
     * @return list<mixed>
     */
    private function itemsOf(array $structure, string $path): array
    {
        $found = [];
        $this->collect($structure, self::tokens($path), $found);
        $items = [];
        foreach ($found as $item) {
            $items[] = $item;
        }

        return $items;
    }

    /**
     * Collects references to the values a path points at.
     *
     * @param list<string> $tokens
     * @param list<mixed> $found
     */
    private function collect(mixed &$node, array $tokens, array &$found): void
    {
        if ($tokens === []) {
            $found[] = &$node;

            return;
        }
        if (!is_array($node)) {
            return;
        }
        $token = array_shift($tokens);
        if ($token === '[*]') {
            if (!array_is_list($node)) {
                return;
            }
            foreach ($node as &$child) {
                $this->collect($child, $tokens, $found);
            }
            unset($child);

            return;
        }
        if (array_key_exists($token, $node)) {
            $this->collect($node[$token], $tokens, $found);
        }
    }

    /**
     * The steps of a path: `[*]` or a member name.
     *
     * @return list<string>
     */
    private static function tokens(string $path): array
    {
        preg_match_all('/\[\*\]|[A-Za-z0-9_]+/', $path, $matches);

        return $matches[0];
    }

    /**
     * @return array<mixed>
     * @throws ServiceException 400 `invalid_structure`
     */
    private function decode(string $fieldName, string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new ServiceException(
                self::INVALID_STRUCTURE,
                Response::HTTP_BAD_REQUEST,
                ['code' => self::INVALID_STRUCTURE, 'field' => $fieldName],
            );
        }

        return $decoded;
    }

    /**
     * @return list<Declaration>
     */
    private static function normalize(string $fieldName, mixed $declared): array
    {
        if (!is_array($declared) || !array_is_list($declared)) {
            throw new \LogicException(sprintf('Field "%s": config.text_keys is a list of {items, id, texts}.', $fieldName));
        }

        $normalized = [];
        foreach ($declared as $declaration) {
            if (!is_array($declaration)) {
                throw new \LogicException(sprintf('Field "%s": a text_keys declaration is an object.', $fieldName));
            }
            $children = [];
            foreach (is_array($declaration['children'] ?? null) ? $declaration['children'] : [] as $child) {
                if (!is_array($child) || !is_string($child['segment'] ?? null) || $child['segment'] === '') {
                    throw new \LogicException(sprintf('Field "%s": a child declaration needs "items", "id", "texts" and a "segment".', $fieldName));
                }
                [$items, $id, $texts] = self::parts($fieldName, $child, false);
                $children[] = ['items' => $items, 'id' => $id, 'texts' => $texts, 'segment' => $child['segment'], 'named' => ($child['named'] ?? false) === true];
            }
            [$items, $id, $texts] = self::parts($fieldName, $declaration, $children !== []);
            $normalized[] = ['items' => $items, 'id' => $id, 'texts' => $texts, 'named' => ($declaration['named'] ?? false) === true, 'children' => $children];
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $declaration
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private static function parts(string $fieldName, array $declaration, bool $textsMayBeEmpty): array
    {
        $texts = $declaration['texts'] ?? null;
        if (!is_string($declaration['items'] ?? null) || !is_string($declaration['id'] ?? null) || !is_array($texts) || ($texts === [] && !$textsMayBeEmpty)) {
            throw new \LogicException(sprintf('Field "%s": a text_keys declaration needs "items", "id" and a non-empty "texts" list.', $fieldName));
        }
        $members = [];
        foreach ($texts as $member) {
            if (!is_string($member) || $member === '') {
                throw new \LogicException(sprintf('Field "%s": a text member is a non-empty string.', $fieldName));
            }
            $members[] = $member;
        }

        return [$declaration['items'], $declaration['id'], $members];
    }
}
