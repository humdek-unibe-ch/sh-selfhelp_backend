<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

/**
 * CSV token form of a translation value (K2 / K2a): writes the tokens of {@see InlineMarkup} as `{1}`...`{/1}`, `{2/}`
 * and `{{variables}}`, and reads them back against the tag table of the source. Split from InlineMarkup (task
 * 2026-12-08-architecture-cleanup part 10).
 *
 * @phpstan-import-type TagTable from InlineMarkup
 * @phpstan-import-type TokenList from InlineMarkup
 */
final class InlineMarkupCsv
{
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
                    $tokens[] = InlineMarkup::tokText($text);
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
                $tokens[] = InlineMarkup::tokVariable($varSeen[$raw], $raw);
                $i = $end + 2;
                continue;
            }
            if ($value[$i] === '{' && preg_match('/\G\{(\/?[0-9]+|\/?t[0-9]+|t?[0-9]+\/)\}/', $value, $match, 0, $i) === 1) {
                if ($text !== '') {
                    $tokens[] = InlineMarkup::tokText($text);
                    $text = '';
                }
                $body = $match[1];
                if (str_ends_with($body, '/')) {
                    $id = substr($body, 0, -1);
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $tokens[] = InlineMarkup::tokSingle($id);
                } elseif (str_starts_with($body, '/')) {
                    $id = substr($body, 1);
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $tokens[] = InlineMarkup::tokClose($id);
                } else {
                    $id = $body;
                    if (!isset($table['tags'][$id])) {
                        return null;
                    }
                    $entry = $table['tags'][$id];
                    if ($entry['single'] !== null && $entry['open'] === null) {
                        $tokens[] = InlineMarkup::tokSingle($id);
                    } else {
                        $tokens[] = InlineMarkup::tokOpen($id);
                    }
                }
                $i += strlen($match[0]);
                continue;
            }
            $text .= $value[$i];
            ++$i;
        }
        if ($text !== '') {
            $tokens[] = InlineMarkup::tokText($text);
        }

        return $tokens;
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
