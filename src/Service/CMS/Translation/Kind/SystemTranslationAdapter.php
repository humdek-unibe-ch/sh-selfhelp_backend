<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Core\LookupService;
use App\Service\Text\SystemTextCatalogue;
use App\Service\Text\SystemTextResolver;
use App\Service\Text\SystemTextService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The system texts (owner `system`, id 0): one unit per catalogue key, `text:system:0:<key>`. The value in a language
 * is the language's override, else the text it shows today (shipped or inherited). Read with `admin.text.read`,
 * written with `admin.text.update` through {@see SystemTextService::writeEntries()} (cache category `texts` and the
 * `texts` notice its own). The default language is a target too: an override has no other editor than this screen and
 * the System texts screen. Live.
 */
final class SystemTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly SystemTextService $systemTexts,
        private readonly SystemTextCatalogue $catalogue,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::SYSTEM;
    }

    public function readPermissions(): array
    {
        return ['admin.text.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.text.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        if (!$caller->readsKind(TranslationKind::SYSTEM) || ($itemIds !== null && !in_array(SystemTextResolver::OWNER_ID, $itemIds, true))) {
            return [];
        }
        $mayUpdate = $caller->updatesKind(TranslationKind::SYSTEM);
        $units = [];
        foreach ($this->systemTexts->listForAdmin()['entries'] as $entry) {
            $values = [];
            foreach ($entry['values'] as $value) {
                $values[$value['language_id']] = $value['override'] ?? $value['value'];
            }
            $unit = new TranslationUnitRow(
                TranslationUnitId::text(TranslationKind::SYSTEM, SystemTextResolver::OWNER_ID, $entry['key']),
                TranslationKind::SYSTEM,
                SystemTextResolver::OWNER_ID,
                'System texts',
                'System texts › ' . $entry['group'] . ' › ' . $entry['key'],
                $entry['format'],
                $values,
                true,
                $mayUpdate,
                null,
                null,
                'text',
                $entry['key'],
            );
            if ($unit->exists()) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        if (!mb_check_encoding($value, 'UTF-8') || strlen($value) > 65535) {
            return false;
        }
        $entry = $row->fieldName !== null ? $this->catalogue->entry($row->fieldName) : null;
        foreach ($entry->requiredPlaceholders ?? [] as $placeholder) {
            if (!str_contains($value, '{{' . $placeholder . '}}')) {
                return false;
            }
        }

        return true;
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        $results = [];
        foreach ($writes as $write) {
            try {
                $this->systemTexts->writeEntries(
                    [['key' => $write->unit->name, 'language_id' => $languageId, 'content' => $write->value]],
                    LookupService::DATA_REVISION_SOURCES_TRANSLATION,
                );
                $results[$write->unit->unitId] = null;
            } catch (ServiceException $e) {
                $results[$write->unit->unitId] = match ($e->getCode()) {
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => throw $e,
                };
            }
        }

        return $results;
    }
}
