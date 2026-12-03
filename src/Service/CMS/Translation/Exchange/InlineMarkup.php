<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitRow;

/**
 * Tag-safe file exchange for translation values (K2 / K2a): a hand-written lexer that keeps the exact bytes of every
 * HTML tag, protects `{{variables}}`, and rebuilds stored HTML from the source's own tags. No DOM serialisation of the
 * HTML and no HTML-parser dependency. Tag tokens and entity decode/escape apply only when the unit's storage
 * {@see TranslationUnitRow::$format} is `html` (not `text` / `markdown`, and never for field type `code`).
 *
 * @phpstan-type TagEntry array{id: string, open: string|null, close: string|null, single: string|null}
 * @phpstan-type TagTable array{tags: array<string, TagEntry>}
 * @phpstan-type Token array{type: 'text'|'open'|'close'|'single'|'variable', id?: string, text?: string, raw?: string}
 * @phpstan-type TokenList list<Token>
 * @phpstan-type ScanTag array{kind: 'tag', raw: string, name: string, closing: bool, self_closing: bool}
 * @phpstan-type ScanPlain array{kind: 'text'|'variable', raw: string}
 * @phpstan-type ScanPiece ScanTag|ScanPlain
 */
final class InlineMarkup
{
    /** Void HTML element names (lowercase): always a single tag, never a pair. */
    private const VOID = [
        'area' => true, 'base' => true, 'br' => true, 'col' => true, 'embed' => true, 'hr' => true,
        'img' => true, 'input' => true, 'link' => true, 'meta' => true, 'param' => true, 'source' => true,
        'track' => true, 'wbr' => true,
    ];

    /**
     * Whether this unit tokenizes HTML tags in the file (K2a). Decided by storage `format`; field type `code` never.
     */
    public static function protectTags(string $format, string $fieldType = ''): bool
    {
        if ($fieldType === 'code') {
            return false;
        }

        return $format === TranslationUnitRow::FORMAT_HTML;
    }

    /**
     * Build the tag table of a source value (ids 1, 2, …) and of tags that appear only in the stored target (t1, t2, …).
     * Each occurrence gets its own id, even when the tag bytes are identical (several `<p>` pairs are 1, 3, …).
     *
     * @return TagTable
     */
    public static function buildTable(string $source, ?string $storedTarget): array
    {
        $table = ['tags' => []];
        $next = 1;
        self::registerTags($source, $table, $next, false);
        if ($storedTarget !== null && $storedTarget !== '') {
            $sourceOpen = [];
            $sourceSingle = [];
            foreach ($table['tags'] as $entry) {
                if ($entry['open'] !== null) {
                    $sourceOpen[$entry['open']] = true;
                }
                if ($entry['single'] !== null) {
                    $sourceSingle[$entry['single']] = true;
                }
                if ($entry['close'] !== null) {
                    $sourceOpen[$entry['close']] = true; // closer bytes that belong to a source pair
                }
            }
            $tNext = 1;
            self::registerTargetOnlyTags($storedTarget, $table, $tNext, $sourceOpen, $sourceSingle);
        }

        return $table;
    }

    /**
     * Tokenize one value against the table of its source (and stored target). `$protectTags` false keeps only variables.
     *
     * @param TagTable|null $table when null, built from `$source` and `$storedTarget`
     * @return TokenList
     */
    public static function tokenize(string $source, ?string $storedTarget, string $value, bool $protectTags = true, ?array $table = null): array
    {
        $table ??= self::buildTable($source, $storedTarget);
        if (!$protectTags) {
            return self::tokenizeVariablesOnly($value);
        }

        return self::tokenizeWithTags($value, $table);
    }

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
     * CSV token form: `{1}…{/1}`, `{2/}`, variables stay `{{token}}`. A literal `{` that would read as a token is `\{`.
     * For HTML units, text is entity-decoded before writing; plain/markdown/code stay byte-transparent.
     *
     * @param TokenList $tokens
     */
    public static function toCsv(array $tokens, bool $decodeEntities = true): string
    {
        $out = '';
        foreach ($tokens as $token) {
            $text = $token['text'] ?? '';
            if ($token['type'] === 'text' && $decodeEntities) {
                $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $out .= match ($token['type']) {
                'text' => self::escapeCsvText($text),
                'open' => '{' . ($token['id'] ?? '') . '}',
                'close' => '{/' . ($token['id'] ?? '') . '}',
                'single' => '{' . ($token['id'] ?? '') . '/}',
                'variable' => $token['raw'] ?? '',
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
     * Read a CSV token string. Unknown ids yield null.
     *
     * @param TagTable $table
     * @return TokenList|null
     */
    public static function fromCsv(string $value, array $table): ?array
    {
        $tokens = [];
        $varSeen = [];
        $varNext = 1;
        $length = strlen($value);
        $i = 0;
        $text = '';
        while ($i < $length) {
            if ($value[$i] === '\\' && $i + 1 < $length && $value[$i + 1] === '{') {
                $text .= '{';
                $i += 2;
                continue;
            }
            if ($value[$i] === '{' && $i + 1 < $length && $value[$i + 1] === '{') {
                if ($text !== '') {
                    $tokens[] = self::tokText($text);
                    $text = '';
                }
                $end = strpos($value, '}}', $i + 2);
                if ($end === false) {
                    $text .= substr($value, $i);
                    break;
                }
                $raw = substr($value, $i, $end + 2 - $i);
                if (!isset($varSeen[$raw])) {
                    $varSeen[$raw] = 'v' . $varNext;
                    ++$varNext;
                }
                $tokens[] = self::tokVariable($varSeen[$raw], $raw);
                $i = $end + 2;
                continue;
            }
            if ($value[$i] === '{' && preg_match('/\G\{(\/?[0-9]+|\/?t[0-9]+|t?[0-9]+\/)\}/', $value, $match, 0, $i) === 1) {
                if ($text !== '') {
                    $tokens[] = self::tokText($text);
                    $text = '';
                }
                $body = $match[1];
                if (str_ends_with($body, '/')) {
                    $id = substr($body, 0, -1);
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $tokens[] = self::tokSingle($id);
                } elseif (str_starts_with($body, '/')) {
                    $id = substr($body, 1);
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $tokens[] = self::tokClose($id);
                } else {
                    $id = $body;
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $entry = $table['tags'][$id];
                    if ($entry['single'] !== null && $entry['open'] === null) {
                        $tokens[] = self::tokSingle($id);
                    } else {
                        $tokens[] = self::tokOpen($id);
                    }
                }
                $i += strlen($match[0]);
                continue;
            }
            $text .= $value[$i];
            ++$i;
        }
        if ($text !== '') {
            $tokens[] = self::tokText($text);
        }

        return $tokens;
    }

    /**
     * Write tokens back as the stored value: each id becomes the exact tag bytes of the table. When `$escapeText` is
     * true (HTML import), decoded Unicode from the file is HTML-escaped (`htmlspecialchars` + `&nbsp;`). When false
     * (tokenize round-trip or plain/markdown/code), text bytes are kept as they are.
     *
     * @param TokenList $tokens
     * @param TagTable $table
     */
    public static function rebuild(array $tokens, array $table, bool $escapeText = false): string
    {
        $out = '';
        foreach ($tokens as $token) {
            switch ($token['type']) {
                case 'text':
                    $text = $token['text'] ?? '';
                    $out .= $escapeText ? self::htmlEscape($text) : $text;
                    break;
                case 'open':
                    $out .= $table['tags'][$token['id'] ?? '']['open'] ?? '';
                    break;
                case 'close':
                    $out .= $table['tags'][$token['id'] ?? '']['close'] ?? '';
                    break;
                case 'single':
                    $entry = $table['tags'][$token['id'] ?? ''] ?? null;
                    $out .= $entry['single'] ?? $entry['open'] ?? '';
                    break;
                case 'variable':
                    $out .= $token['raw'] ?? '';
                    break;
            }
        }

        return $out;
    }

    /**
     * Import checks: unknown / broken / crossed / missing source tag ids → `tags_mismatch`; different variable sets →
     * `variables_mismatch`. Otherwise null.
     *
     * @param TokenList $sourceTokens
     * @param TokenList $targetTokens
     */
    public static function check(array $sourceTokens, array $targetTokens): ?string
    {
        $sourceTagIds = self::sourceTagIds($sourceTokens);
        $stack = [];
        $seen = [];
        foreach ($targetTokens as $token) {
            $type = $token['type'];
            if ($type === 'text' || $type === 'variable') {
                continue;
            }
            $id = $token['id'] ?? '';
            if ($id === '') {
                return TranslationRefusal::TAGS_MISMATCH;
            }
            // Unknown id: not a source tag and not a target-only `t…` id.
            if (!isset($sourceTagIds[$id]) && preg_match('/^t[0-9]+$/', $id) !== 1) {
                return TranslationRefusal::TAGS_MISMATCH;
            }
            if ($type === 'open') {
                $stack[] = $id;
                $seen[$id] = true;
                continue;
            }
            if ($type === 'close') {
                if ($stack === [] || end($stack) !== $id) {
                    return TranslationRefusal::TAGS_MISMATCH;
                }
                array_pop($stack);
                $seen[$id] = true;
                continue;
            }
            // single
            $seen[$id] = true;
        }
        if ($stack !== []) {
            return TranslationRefusal::TAGS_MISMATCH;
        }
        foreach ($sourceTagIds as $id => $_) {
            if (!isset($seen[$id])) {
                return TranslationRefusal::TAGS_MISMATCH;
            }
        }

        $sourceVars = self::variableSet($sourceTokens);
        $targetVars = self::variableSet($targetTokens);
        if ($sourceVars !== $targetVars) {
            return TranslationRefusal::VARIABLES_MISMATCH;
        }

        return null;
    }

    /**
     * Compare token ids, variables and text for an unedited import, ignoring line endings. Decode entities for HTML.
     *
     * @param TokenList $a
     * @param TokenList $b
     */
    public static function sameTokenForm(array $a, array $b, bool $decodeEntities): bool
    {
        $na = self::normalizeTokenForm($a, $decodeEntities);
        $nb = self::normalizeTokenForm($b, $decodeEntities);

        return $na === $nb;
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
     */
    private static function registerTags(string $html, array &$table, int &$next, bool $targetOnly): void
    {
        $stack = [];
        foreach (self::scan($html, true) as $piece) {
            if ($piece['kind'] !== 'tag') {
                continue;
            }
            $bytes = $piece['raw'];
            $name = $piece['name'];
            $closing = $piece['closing'];
            $selfClosing = $piece['self_closing'] || isset(self::VOID[$name]);
            $id = ($targetOnly ? 't' : '') . (string) $next;

            if ($closing) {
                if ($stack !== [] && end($stack)['name'] === $name) {
                    $open = array_pop($stack);
                    $openEntry = $table['tags'][$open['id']];
                    $openEntry['close'] = $bytes;
                    $table['tags'][$open['id']] = $openEntry;
                    continue;
                }
                ++$next;
                $table['tags'][$id] = self::tagEntry($id, null, $bytes, $bytes);
                continue;
            }

            ++$next;
            if ($selfClosing) {
                $table['tags'][$id] = self::tagEntry($id, null, null, $bytes);
                continue;
            }

            $table['tags'][$id] = self::tagEntry($id, $bytes, null, null);
            $stack[] = ['name' => $name, 'id' => $id];
        }
        foreach ($stack as $left) {
            $leftEntry = $table['tags'][$left['id']];
            if ($leftEntry['close'] === null) {
                $leftEntry['single'] = $leftEntry['open'];
                $leftEntry['open'] = null;
                $table['tags'][$left['id']] = $leftEntry;
            }
        }
    }

    /**
     * Register tags of the stored target whose exact bytes are not any source tag (ids t1, t2, …).
     *
     * @param TagTable $table
     * @param array<string, true> $sourceBytes
     * @param array<string, true> $sourceSingles
     */
    private static function registerTargetOnlyTags(
        string $html,
        array &$table,
        int &$next,
        array $sourceBytes,
        array $sourceSingles,
    ): void {
        $sourceAll = $sourceBytes + $sourceSingles;
        foreach ($table['tags'] as $entry) {
            if ($entry['close'] !== null) {
                $sourceAll[$entry['close']] = true;
            }
        }
        $stack = [];
        foreach (self::scan($html, true) as $piece) {
            if ($piece['kind'] !== 'tag') {
                continue;
            }
            $bytes = $piece['raw'];
            if (isset($sourceAll[$bytes])) {
                // A source tag (or its closer): skip; pairing of target-only tags uses only new bytes.
                if ($piece['closing'] && $stack !== [] && end($stack)['name'] === $piece['name']) {
                    array_pop($stack);
                }
                continue;
            }
            $name = $piece['name'];
            $selfClosing = $piece['self_closing'] || isset(self::VOID[$name]);
            $id = 't' . $next;

            if ($piece['closing']) {
                if ($stack !== [] && end($stack)['name'] === $name) {
                    $open = array_pop($stack);
                    $openEntry = $table['tags'][$open['id']];
                    $openEntry['close'] = $bytes;
                    $table['tags'][$open['id']] = $openEntry;
                    continue;
                }
                ++$next;
                $table['tags'][$id] = self::tagEntry($id, null, $bytes, $bytes);
                continue;
            }

            ++$next;
            if ($selfClosing) {
                $table['tags'][$id] = self::tagEntry($id, null, null, $bytes);
                continue;
            }
            $table['tags'][$id] = self::tagEntry($id, $bytes, null, null);
            $stack[] = ['name' => $name, 'id' => $id];
        }
        foreach ($stack as $left) {
            $leftEntry = $table['tags'][$left['id']];
            if ($leftEntry['close'] === null) {
                $leftEntry['single'] = $leftEntry['open'];
                $leftEntry['open'] = null;
                $table['tags'][$left['id']] = $leftEntry;
            }
        }
    }

    /**
     * @param TagTable $table
     * @return TokenList
     */
    private static function tokenizeWithTags(string $value, array $table): array
    {
        $tokens = [];
        $varSeen = [];
        $varNext = 1;
        $used = [];
        $stack = [];
        foreach (self::scan($value, true) as $piece) {
            if ($piece['kind'] === 'variable') {
                $raw = $piece['raw'];
                if (!isset($varSeen[$raw])) {
                    $varSeen[$raw] = 'v' . $varNext;
                    ++$varNext;
                }
                $tokens[] = self::tokVariable($varSeen[$raw], $raw);
                continue;
            }
            if ($piece['kind'] === 'text') {
                if ($piece['raw'] !== '') {
                    $tokens[] = self::tokText($piece['raw']);
                }
                continue;
            }
            $bytes = $piece['raw'];
            $name = $piece['name'];
            $selfClosing = $piece['self_closing'] || isset(self::VOID[$name]);

            if ($piece['closing']) {
                if ($stack !== []) {
                    $openId = array_pop($stack);
                    $tokens[] = self::tokClose($openId);
                    continue;
                }
                $id = self::claimTag($table, $used, static fn (array $e): bool => $e['single'] === $bytes || $e['close'] === $bytes);
                if ($id === null) {
                    $tokens[] = self::tokText($bytes);
                    continue;
                }
                $tokens[] = self::tokSingle($id);
                continue;
            }

            if ($selfClosing) {
                $id = self::claimTag($table, $used, static fn (array $e): bool => $e['single'] === $bytes);
                if ($id === null) {
                    $tokens[] = self::tokText($bytes);
                    continue;
                }
                $tokens[] = self::tokSingle($id);
                continue;
            }

            $id = self::claimTag($table, $used, static fn (array $e): bool => $e['open'] === $bytes
                || ($e['single'] === $bytes && $e['open'] === null && $e['close'] === null));
            if ($id === null) {
                $tokens[] = self::tokText($bytes);
                continue;
            }
            $entry = $table['tags'][$id];
            if ($entry['open'] === null && $entry['single'] !== null) {
                $tokens[] = self::tokSingle($id);
            } else {
                $stack[] = $id;
                $tokens[] = self::tokOpen($id);
            }
        }

        return $tokens;
    }

    /**
     * Claim the next unused table entry that matches the predicate (first unused in id order).
     *
     * @param TagTable $table
     * @param array<string, true> $used
     * @param callable(TagEntry): bool $matches
     * @param-out array<string, true> $used
     */
    private static function claimTag(array $table, array &$used, callable $matches): ?string
    {
        foreach ($table['tags'] as $id => $entry) {
            if (isset($used[$id])) {
                continue;
            }
            if ($matches($entry)) {
                $idString = (string) $id;
                $used[$idString] = true;

                return $idString;
            }
        }

        return null;
    }

    /**
     * @return TokenList
     */
    private static function tokenizeVariablesOnly(string $value): array
    {
        $tokens = [];
        $varSeen = [];
        $varNext = 1;
        foreach (self::scan($value, false) as $piece) {
            if ($piece['kind'] === 'variable') {
                $raw = $piece['raw'];
                if (!isset($varSeen[$raw])) {
                    $varSeen[$raw] = 'v' . $varNext;
                    ++$varNext;
                }
                $tokens[] = self::tokVariable($varSeen[$raw], $raw);
                continue;
            }
            if ($piece['raw'] !== '') {
                $tokens[] = self::tokText($piece['raw']);
            }
        }

        return $tokens;
    }

    /**
     * Lex HTML (or plain text) into tags, variables and text. Tags keep their exact bytes.
     *
     * @return list<ScanPiece>
     */
    private static function scan(string $value, bool $withTags): array
    {
        $pieces = [];
        $length = strlen($value);
        $i = 0;
        $text = '';
        while ($i < $length) {
            if ($value[$i] === '{' && $i + 1 < $length && $value[$i + 1] === '{') {
                $end = strpos($value, '}}', $i + 2);
                if ($end !== false) {
                    if ($text !== '') {
                        $pieces[] = self::scanPlain('text', $text);
                        $text = '';
                    }
                    $pieces[] = self::scanPlain('variable', substr($value, $i, $end + 2 - $i));
                    $i = $end + 2;
                    continue;
                }
            }
            if ($withTags && $value[$i] === '<') {
                $tag = self::readTag($value, $i);
                if ($tag !== null) {
                    if ($text !== '') {
                        $pieces[] = self::scanPlain('text', $text);
                        $text = '';
                    }
                    $pieces[] = $tag['piece'];
                    $i = $tag['next'];
                    continue;
                }
            }
            $text .= $value[$i];
            ++$i;
        }
        if ($text !== '') {
            $pieces[] = self::scanPlain('text', $text);
        }

        return $pieces;
    }

    /**
     * @return array{piece: ScanTag, next: int}|null
     */
    private static function readTag(string $value, int $start): ?array
    {
        $length = strlen($value);
        if ($start >= $length || $value[$start] !== '<') {
            return null;
        }
        // Comments / doctype / processing instructions: treat as opaque text (not a formatting tag).
        if ($start + 1 < $length && ($value[$start + 1] === '!' || $value[$start + 1] === '?')) {
            return null;
        }
        $i = $start + 1;
        $closing = false;
        if ($i < $length && $value[$i] === '/') {
            $closing = true;
            ++$i;
        }
        if ($i >= $length || !preg_match('/[A-Za-z]/', $value[$i])) {
            return null;
        }
        $nameStart = $i;
        while ($i < $length && preg_match('/[A-Za-z0-9:_-]/', $value[$i]) === 1) {
            ++$i;
        }
        $name = strtolower(substr($value, $nameStart, $i - $nameStart));
        // Scan to the end of the tag; do not interpret quotes beyond finding `>`.
        $inQuote = null;
        while ($i < $length) {
            $ch = $value[$i];
            if ($inQuote !== null) {
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                ++$i;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                ++$i;
                continue;
            }
            if ($ch === '>') {
                $raw = substr($value, $start, $i + 1 - $start);
                $selfClosing = str_ends_with(rtrim(substr($raw, 0, -1)), '/');

                return [
                    'piece' => [
                        'kind' => 'tag',
                        'raw' => $raw,
                        'name' => $name,
                        'closing' => $closing,
                        'self_closing' => $selfClosing,
                    ],
                    'next' => $i + 1,
                ];
            }
            ++$i;
        }

        return null;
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
                    $tokens[] = self::tokText($data);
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
                $tokens[] = self::tokOpen($id);
                if (!self::walkXliff($child, $table, $tokens, $varNext)) {
                    return false;
                }
                $tokens[] = self::tokClose($id);
                continue;
            }
            if ($name === 'x') {
                $id = $child->getAttribute('id');
                if ($id === '' || !isset($table['tags'][$id])) {
                    return false;
                }
                $tokens[] = self::tokSingle($id);
                continue;
            }
            if ($name === 'ph') {
                $id = $child->getAttribute('id');
                if ($id === '') {
                    $id = 'v' . $varNext;
                    ++$varNext;
                }
                $tokens[] = self::tokVariable($id, $child->textContent);
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * @param TokenList $tokens
     * @return array<string, true>
     */
    private static function sourceTagIds(array $tokens): array
    {
        $ids = [];
        foreach ($tokens as $token) {
            if (isset($token['id']) && in_array($token['type'], ['open', 'close', 'single'], true)) {
                $id = $token['id'];
                // Source table ids are numeric; t-ids are target-only and need not appear in the target.
                if ($id !== '' && $id[0] !== 't' && $id[0] !== 'v') {
                    $ids[$id] = true;
                }
            }
        }

        return $ids;
    }

    /**
     * @param TokenList $tokens
     * @return list<string>
     */
    private static function variableSet(array $tokens): array
    {
        $set = [];
        foreach ($tokens as $token) {
            if ($token['type'] === 'variable') {
                $set[$token['raw'] ?? ''] = true;
            }
        }
        $keys = array_keys($set);
        sort($keys);

        return $keys;
    }

    /**
     * @param TokenList $tokens
     * @return list<array{type: string, id?: string, text?: string, raw?: string}>
     */
    private static function normalizeTokenForm(array $tokens, bool $decodeEntities): array
    {
        $out = [];
        foreach ($tokens as $token) {
            if ($token['type'] === 'text') {
                $text = preg_replace('/\r\n?/', "\n", $token['text'] ?? '') ?? '';
                if ($decodeEntities) {
                    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $out[] = self::tokText($text);
                continue;
            }
            if ($token['type'] === 'variable') {
                $out[] = self::tokVariable('', $token['raw'] ?? '');
                continue;
            }
            $id = $token['id'] ?? '';
            $out[] = match ($token['type']) {
                'open' => self::tokOpen($id),
                'close' => self::tokClose($id),
                default => self::tokSingle($id),
            };
        }

        return $out;
    }

    /** @return TagEntry */
    private static function tagEntry(string $id, ?string $open, ?string $close, ?string $single): array
    {
        return ['id' => $id, 'open' => $open, 'close' => $close, 'single' => $single];
    }

    /** @return Token */
    private static function tokText(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    /** @return Token */
    private static function tokOpen(string $id): array
    {
        return ['type' => 'open', 'id' => $id];
    }

    /** @return Token */
    private static function tokClose(string $id): array
    {
        return ['type' => 'close', 'id' => $id];
    }

    /** @return Token */
    private static function tokSingle(string $id): array
    {
        return ['type' => 'single', 'id' => $id];
    }

    /** @return Token */
    private static function tokVariable(string $id, string $raw): array
    {
        return ['type' => 'variable', 'id' => $id, 'raw' => $raw];
    }

    /**
     * @param 'text'|'variable' $kind
     * @return ScanPlain
     */
    private static function scanPlain(string $kind, string $raw): array
    {
        return ['kind' => $kind, 'raw' => $raw];
    }

    /** HTML-escape decoded Unicode the way TipTap stores it (`&nbsp;`, `&amp;`, …). */
    private static function htmlEscape(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8');

        return str_replace("\u{a0}", '&nbsp;', $escaped);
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

    private static function escapeCsvText(string $text): string
    {
        $out = '';
        $length = strlen($text);
        $i = 0;
        while ($i < $length) {
            if ($text[$i] === '{' && preg_match('/\G\{(\/?[0-9]+|\/?t[0-9]+|t?[0-9]+\/)\}/', $text, $match, 0, $i) === 1) {
                $out .= '\\' . $match[0];
                $i += strlen($match[0]);
                continue;
            }
            $out .= $text[$i];
            ++$i;
        }

        return $out;
    }
}
