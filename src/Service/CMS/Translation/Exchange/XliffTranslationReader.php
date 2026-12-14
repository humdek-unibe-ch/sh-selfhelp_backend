<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Exchange;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads an XLIFF 1.2 file of translation units (contract C12). External entities and network access are off; a DTD
 * or an entity declaration is refused without reading a file or opening a socket (byte search and, after load, a
 * doctype node — F468). Source and target are returned in their file form (inline `<g>` / `<x/>` / `<ph>` XML); the
 * import rebuilds stored HTML from the source's tag table. Unknown elements are ignored at the trans-unit level; an
 * unknown inline element inside source/target is kept so the import can refuse it.
 *
 * @phpstan-type ParsedFile array{format: 'xliff', source_locale: string, target_locale: string, lines: list<TranslationExchangeLine>}
 */
final class XliffTranslationReader
{
    public const ERROR_INVALID_FILE = 'invalid_translation_file';

    /**
     * @return ParsedFile
     * @throws ServiceException
     */
    public function read(string $content): array
    {
        if ($content === '') {
            throw self::bad('The XLIFF file is empty.');
        }
        // A DTD or entity declaration would let the parser follow an external resource; refuse before loading.
        if (preg_match('/<!DOCTYPE\b/i', $content) === 1 || preg_match('/<!ENTITY\b/i', $content) === 1) {
            throw self::bad('The XLIFF file must not contain a DTD or an entity declaration.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            $loaded = @$document->loadXML($content, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING);
            if ($loaded !== true) {
                throw self::bad('The XLIFF file is not well-formed XML.');
            }
            // F468: a UTF-16 (or otherwise encoded) file can bypass the byte search; refuse a parsed doctype too.
            if ($document->doctype !== null) {
                throw self::bad('The XLIFF file must not contain a DTD or an entity declaration.');
            }

            $files = $document->getElementsByTagName('file');
            if ($files->length < 1) {
                throw self::bad('The XLIFF file has no <file> element.');
            }
            $file = $files->item(0);
            if (!$file instanceof \DOMElement) {
                throw self::bad('The XLIFF file has no <file> element.');
            }
            $sourceLocale = trim($file->getAttribute('source-language'));
            $targetLocale = trim($file->getAttribute('target-language'));
            if ($sourceLocale === '' || $targetLocale === '') {
                throw self::bad('The XLIFF <file> must name source-language and target-language.');
            }

            $ns = XliffTranslationWriter::NAMESPACE;
            $lines = [];
            $units = $document->getElementsByTagName('trans-unit');
            for ($i = 0, $n = $units->length; $i < $n; ++$i) {
                $unit = $units->item($i);
                if (!$unit instanceof \DOMElement) {
                    continue;
                }
                $unitId = trim($unit->getAttribute('id'));
                if ($unitId === '') {
                    continue;
                }
                $format = $unit->getAttributeNS($ns, 'format');
                if ($format === '') {
                    $format = $unit->getAttribute('sh:format');
                }
                if ($format === '' || !in_array($format, [TranslationUnitRow::FORMAT_TEXT, TranslationUnitRow::FORMAT_MARKDOWN, TranslationUnitRow::FORMAT_HTML], true)) {
                    $format = TranslationUnitRow::FORMAT_TEXT;
                }
                $fieldType = $unit->getAttributeNS($ns, 'field-type');
                if ($fieldType === '') {
                    $fieldType = $unit->getAttribute('sh:field-type');
                }
                if ($fieldType === '') {
                    $fieldType = 'text';
                }
                $sourceHash = $unit->getAttributeNS($ns, 'source-hash');
                if ($sourceHash === '') {
                    $sourceHash = $unit->getAttribute('sh:source-hash');
                }
                $targetHash = $unit->getAttributeNS($ns, 'target-hash');
                if ($targetHash === '') {
                    $targetHash = $unit->getAttribute('sh:target-hash');
                }

                $sourceEl = self::childElement($unit, 'source');
                $targetEl = self::childElement($unit, 'target');
                $noteEl = self::childElement($unit, 'note');
                $source = $sourceEl !== null ? InlineMarkupXliff::serializeXliffChildren($sourceEl) : '';
                $target = $targetEl !== null ? InlineMarkupXliff::serializeXliffChildren($targetEl) : '';
                $note = $noteEl !== null ? $noteEl->textContent : '';
                $parsed = TranslationUnitId::parse($unitId);
                $kind = $parsed !== null ? $parsed->kind : TranslationKind::PAGE;
                $itemLabel = '';
                $parent = $unit->parentNode;
                if ($parent instanceof \DOMElement && strtolower((string) ($parent->localName ?? $parent->nodeName)) === 'group') {
                    $itemLabel = $parent->getAttribute('resname');
                }

                $lines[] = new TranslationExchangeLine(
                    $unitId,
                    $kind,
                    $itemLabel,
                    $note,
                    $format,
                    $source === '' ? null : $source,
                    $target,
                    $sourceHash,
                    $targetHash,
                    $fieldType,
                );
            }

            return [
                'format' => 'xliff',
                'source_locale' => $sourceLocale,
                'target_locale' => $targetLocale,
                'lines' => $lines,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function childElement(\DOMElement $parent, string $localName): ?\DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $name = $child->localName ?? $child->nodeName;
            if (strcasecmp((string) $name, $localName) === 0) {
                return $child;
            }
        }

        return null;
    }

    private static function bad(string $message): ServiceException
    {
        return ServiceException::withText(self::ERROR_INVALID_FILE, $message, Response::HTTP_BAD_REQUEST, ['code' => self::ERROR_INVALID_FILE]);
    }
}
