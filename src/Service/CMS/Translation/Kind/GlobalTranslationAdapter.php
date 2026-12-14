<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Service\CMS\GlobalVariableService;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Text\TextStore;
use Symfony\Component\HttpFoundation\Response;

/**
 * The global values (owner `global`, id 0): one unit per variable, `text:global:0:<name>`. Read with
 * `admin.text.read`, written with `admin.text.update` through {@see GlobalVariableService::writeText()} (journal kind
 * `global_values`, door `translation`, page caches and the `global_values` notice its own). The default language is a
 * target too: a global value has no other editor than this screen and the global values screen. Live.
 */
final class GlobalTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly GlobalVariableService $globals,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::GLOBAL;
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
        if (!$caller->readsKind(TranslationKind::GLOBAL) || ($itemIds !== null && !in_array(GlobalVariableService::OWNER_ID, $itemIds, true))) {
            return [];
        }
        $mayUpdate = $caller->updatesKind(TranslationKind::GLOBAL);
        $units = [];
        foreach ($this->texts->all(TextStore::OWNER_GLOBAL, [GlobalVariableService::OWNER_ID])[GlobalVariableService::OWNER_ID] ?? [] as $name => $values) {
            $unit = new TranslationUnitRow(
                TranslationUnitId::text(TranslationKind::GLOBAL, GlobalVariableService::OWNER_ID, (string) $name),
                TranslationKind::GLOBAL,
                GlobalVariableService::OWNER_ID,
                'Global values',
                'Global values › {{globals.' . $name . '}}',
                TranslationUnitRow::FORMAT_TEXT,
                $values,
                true,
                $mayUpdate,
                null,
                null,
                'text',
                (string) $name,
                ['context' => 'global', 'id' => null],
            );
            if ($unit->exists()) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && strlen($value) <= 65535;
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        $results = [];
        foreach ($writes as $write) {
            try {
                $this->globals->writeText($write->unit->name, $languageId, $write->value);
                $results[$write->unit->unitId] = null;
            } catch (ServiceException $e) {
                $results[$write->unit->unitId] = match ($e->getCode()) {
                    Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => throw $e,
                };
            }
        }

        return $results;
    }
}
