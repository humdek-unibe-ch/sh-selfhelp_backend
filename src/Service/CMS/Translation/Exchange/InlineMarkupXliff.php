<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

/**
 * XLIFF 1.2 inline content of a translation value (K2 / K2a): writes the tokens of {@see InlineMarkup} as `<g>`, `<x/>`
 * and `<ph>`, and reads them back against the tag table of the source. Split from InlineMarkup (task
 * 2026-12-08-architecture-cleanup part 10).
 *
 * @phpstan-import-type TagTable from InlineMarkup
 * @phpstan-import-type TokenList from InlineMarkup
 */
final class InlineMarkupXliff
{
    /**
     * XLIFF 1.2 inline content: pairs as `<g>`, singles as `<x/>`, variables as `<ph>`. For HTML units, text is
     * entity-decoded then XML-escaped; for plain/markdown/code, text is XML-escaped as stored (no entity decode).
     * CR, LF and tab stay character references.
     *
     * @param TokenList $tokens
     */
    public static function toXliff(array $tokens, bool $decodeEntities = true): string
    {
        $out = '';
        foreach ($tokens as $token) {
            $out .= match ($token['type']) {
                'text' => self::escXmlText(
                    $decodeEntities
                        ? html_entity_decode($token['text'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')
                        : ($token['text'] ?? ''),
                ),
                'open' => '<g id="' . self::escXmlAttr($token['id'] ?? '') . '">',
                'close' => '</g>',
                'single' => '<x id="' . self::escXmlAttr($token['id'] ?? '') . '"/>',
                'variable' => '<ph id="' . self::escXmlAttr($token['id'] ?? '') . '">'
                    . self::escXmlText($token['raw'] ?? '') . '</ph>',
            };
        }

        return $out;
    }

    /**
     * Read the children of an XLIFF `<source>` / `<target>` into tokens. An unknown inline element yields null
     * (the import refuses with `tags_mismatch`). Text nodes are the DOM-decoded characters (rebuild HTML-escapes
     * them when `$escapeText` is true for an HTML unit).
     *
     * @param TagTable $table
     * @return TokenList|null
     */
    public static function fromXliff(\DOMElement $element, array $table): ?array
    {
        $tokens = [];
        $varNext = 1;
        if (!self::walkXliff($element, $table, $tokens, $varNext)) {
            return null;
        }

        return $tokens;
    }

    /**
     * Parse the inner XML of an XLIFF source/target (the serialization the reader stores on the exchange line).
     *
     * @param TagTable $table
     * @return TokenList|null
     */
    public static function fromXliffInner(string $innerXml, array $table): ?array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            $wrapped = '<?xml version="1.0" encoding="UTF-8"?><root xmlns="urn:oasis:names:tc:xliff:document:1.2">'
                . $innerXml . '</root>';
            $loaded = @$document->loadXML($wrapped, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
            if ($loaded !== true) {
                return null;
            }
            $root = $document->documentElement;
            if (!$root instanceof \DOMElement) {
                return null;
            }

            return self::fromXliff($root, $table);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Serialize the children of an XLIFF element (g/x/ph and text) so the import can parse them later with a tag table.
     */
    public static function serializeXliffChildren(\DOMElement $element): string
    {
        $out = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= self::escXmlText($child->data);
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = strtolower((string) ($child->localName ?? $child->nodeName));
            if ($name === 'g') {
                $out .= '<g id="' . self::escXmlAttr($child->getAttribute('id')) . '">'
                    . self::serializeXliffChildren($child) . '</g>';
            } elseif ($name === 'x') {
                $out .= '<x id="' . self::escXmlAttr($child->getAttribute('id')) . '"/>';
            } elseif ($name === 'ph') {
                $out .= '<ph id="' . self::escXmlAttr($child->getAttribute('id')) . '">'
                    . self::escXmlText($child->textContent) . '</ph>';
            } else {
                // Unknown inline: keep as a marker the import will refuse.
                $out .= '<' . $name . '/>';
            }
        }

        return $out;
    }

    /**
     * @param TagTable $table
     * @param TokenList $tokens
     * @param-out TokenList $tokens
     */
    private static function walkXliff(\DOMElement $element, array $table, array &$tokens, int &$varNext): bool
    {
        foreach ($element->childNodes as $child) {
            // DOMCdataSection extends DOMText, so one check covers both.
            if ($child instanceof \DOMText) {
                $data = $child->data;
                if ($data !== '') {
                    // DOM gives decoded Unicode; rebuild() HTML-escapes when the unit stores HTML (K2a).
                    $tokens[] = InlineMarkup::tokText($data);
                }
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = strtolower((string) ($child->localName ?? $child->nodeName));
            if ($name === 'g') {
                $id = $child->getAttribute('id');
                if ($id === '' || !isset($table['tags'][$id])) {
                    return false;
                }
                $tokens[] = InlineMarkup::tokOpen($id);
                if (!self::walkXliff($child, $table, $tokens, $varNext)) {
                    return false;
                }
                $tokens[] = InlineMarkup::tokClose($id);
                continue;
            }
            if ($name === 'x') {
                $id = $child->getAttribute('id');
                if ($id === '' || !isset($table['tags'][$id])) {
                    return false;
                }
                $tokens[] = InlineMarkup::tokSingle($id);
                continue;
            }
            if ($name === 'ph') {
                $id = $child->getAttribute('id');
                if ($id === '') {
                    $id = 'v' . $varNext;
                    ++$varNext;
                }
                $tokens[] = InlineMarkup::tokVariable($id, $child->textContent);
                continue;
            }

            return false;
        }

        return true;
    }

    private static function escXmlText(string $value): string
    {
        return str_replace(
            ["\r", "\n", "\t"],
            ['&#13;', '&#10;', '&#9;'],
            htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8'),
        );
    }

    private static function escXmlAttr(string $value): string
    {
        return str_replace(
            ["\r", "\n", "\t"],
            ['&#13;', '&#10;', '&#9;'],
            htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
        );
    }
}
