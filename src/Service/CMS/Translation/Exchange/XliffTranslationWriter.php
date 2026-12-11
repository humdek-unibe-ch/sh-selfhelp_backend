<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;

/**
 * Writes an XLIFF 1.2 file of translation units (contract C11). One `<file>` with the SelfHelp namespace; one
 * `<group>` per item; one `<trans-unit>` per text. Formatting tags become `<g>` / `<x/>` and variables `<ph>` (K2).
 */
final class XliffTranslationWriter
{
    public const NAMESPACE = 'urn:selfhelp:xliff:1';

    /**
     * @param list<TranslationExchangeLine> $lines
     */
    public function write(string $sourceLocale, string $targetLocale, array $lines): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $out .= '<xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2" xmlns:sh="'
            . self::NAMESPACE . '">' . "\n";
        $out .= '  <file original="selfhelp" source-language="' . self::escAttr($sourceLocale)
            . '" target-language="' . self::escAttr($targetLocale) . '" datatype="plaintext">' . "\n";
        $out .= '    <body>' . "\n";

        $currentGroup = null;
        foreach ($lines as $line) {
            $groupId = self::groupId($line);
            if ($groupId !== $currentGroup) {
                if ($currentGroup !== null) {
                    $out .= '      </group>' . "\n";
                }
                $out .= '      <group id="' . self::escAttr($groupId) . '" resname="' . self::escAttr($line->itemLabel) . '">' . "\n";
                $currentGroup = $groupId;
            }
            $state = $line->target === null || $line->target === '' ? 'needs-translation' : 'translated';
            $protectTags = InlineMarkup::protectTags($line->format, $line->fieldType);
            $sourceHtml = $line->source ?? '';
            $targetHtml = $line->target;
            $table = InlineMarkup::buildTable($sourceHtml, $targetHtml);
            $sourceInline = InlineMarkupXliff::toXliff(
                InlineMarkup::tokenize($sourceHtml, $targetHtml, $sourceHtml, $protectTags, $table),
                $protectTags,
            );
            $targetInline = $targetHtml === null || $targetHtml === ''
                ? ''
                : InlineMarkupXliff::toXliff(
                    InlineMarkup::tokenize($sourceHtml, $targetHtml, $targetHtml, $protectTags, $table),
                    $protectTags,
                );
            $out .= '        <trans-unit id="' . self::escAttr($line->unitId) . '" sh:format="' . self::escAttr($line->format)
                . '" sh:field-type="' . self::escAttr($line->fieldType)
                . '" sh:source-hash="' . self::escAttr($line->sourceHash) . '" sh:target-hash="'
                . self::escAttr($line->targetHash) . '">' . "\n";
            $out .= '          <source>' . $sourceInline . '</source>' . "\n";
            $out .= '          <target state="' . $state . '">' . $targetInline . '</target>' . "\n";
            $out .= '          <note from="selfhelp">' . self::escText($line->context) . '</note>' . "\n";
            $out .= '        </trans-unit>' . "\n";
        }
        if ($currentGroup !== null) {
            $out .= '      </group>' . "\n";
        }

        $out .= '    </body>' . "\n";
        $out .= '  </file>' . "\n";
        $out .= '</xliff>' . "\n";

        return $out;
    }

    private static function groupId(TranslationExchangeLine $line): string
    {
        $parsed = TranslationUnitId::parse($line->unitId);
        if ($parsed === null) {
            return $line->kind . ':0';
        }

        return $parsed->kind === TranslationKind::RESOURCE ? $parsed->itemKey() : $parsed->kind . ':' . $parsed->itemId;
    }

    /**
     * Escapes text for an element. A carriage return is written as `&#13;` (F469).
     */
    private static function escText(string $value): string
    {
        return str_replace(
            ["\r", "\n", "\t"],
            ['&#13;', '&#10;', '&#9;'],
            htmlspecialchars($value, ENT_XML1 | ENT_NOQUOTES, 'UTF-8'),
        );
    }

    private static function escAttr(string $value): string
    {
        return str_replace(
            ["\r", "\n", "\t"],
            ['&#13;', '&#10;', '&#9;'],
            htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
        );
    }
}
