<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation\Kind;

use App\Exception\ServiceException;
use App\Service\CMS\Admin\AdminAssetService;
use App\Service\CMS\AssetTexts;
use App\Service\CMS\Translation\Rows;
use App\Service\CMS\Translation\TranslationCaller;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationRefusal;
use App\Service\CMS\Translation\TranslationUnitId;
use App\Service\CMS\Translation\TranslationUnitRow;
use App\Service\Core\LookupService;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Text\TextStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The alt text of assets (owner `asset` of the text store): one unit per asset that has an alt,
 * `text:asset:<asset id>:alt`. Read with `admin.asset.read` and the read grant on the asset, written with
 * `admin.asset.update` and the update grant, through {@see AdminAssetService::writeAltText()} (journal kind `asset`,
 * door `translation`, cache and notice its own). An asset marked deleted is no unit. The alt is live.
 */
final class AssetTranslationAdapter implements TranslationKindAdapter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TextStore $texts,
        private readonly AdminAssetService $assets,
    ) {
    }

    public function kind(): string
    {
        return TranslationKind::ASSET;
    }

    public function readPermissions(): array
    {
        return ['admin.asset.read'];
    }

    public function updatePermissions(): array
    {
        return ['admin.asset.update'];
    }

    public function units(TranslationCaller $caller, ?array $itemIds = null): array
    {
        if (!$caller->readsKind(TranslationKind::ASSET) || $itemIds === []) {
            return [];
        }
        $readable = $caller->idsWithBit(LookupService::RESOURCE_TYPES_ASSET, DataAccessSecurityService::PERMISSION_READ);
        if ($itemIds !== null) {
            $readable = $readable === null ? $itemIds : array_values(array_intersect($readable, $itemIds));
        }
        if ($readable === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name FROM assets WHERE deleted_at IS NULL' . ($readable === null ? '' : ' AND id IN (:ids)') . ' ORDER BY id',
            $readable === null ? [] : ['ids' => $readable],
            $readable === null ? [] : ['ids' => ArrayParameterType::INTEGER],
        );
        $names = [];
        foreach ($rows as $row) {
            $names[Rows::int($row['id'] ?? 0)] = Rows::string($row['name'] ?? '');
        }
        if ($names === []) {
            return [];
        }

        $mayUpdate = $caller->updatesKind(TranslationKind::ASSET);
        $units = [];
        foreach ($this->texts->all(TextStore::OWNER_ASSET, array_keys($names), null, [AssetTexts::ALT]) as $assetId => $byKey) {
            $name = $names[$assetId] ?? ('#' . $assetId);
            $unit = new TranslationUnitRow(
                TranslationUnitId::text(TranslationKind::ASSET, $assetId, AssetTexts::ALT),
                TranslationKind::ASSET,
                $assetId,
                $name,
                'Asset › ' . $name . ' › Alt text',
                TranslationUnitRow::FORMAT_TEXT,
                $byKey[AssetTexts::ALT] ?? [],
                true,
                $mayUpdate && $caller->mayUpdate(LookupService::RESOURCE_TYPES_ASSET, $assetId),
            );
            if ($unit->exists()) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    public function isValidValue(TranslationUnitRow $row, string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= AssetTexts::MAX_ALT_CHARACTERS;
    }

    public function write(TranslationCaller $caller, int $languageId, array $writes, ?string $queuedJobs): array
    {
        $results = [];
        foreach ($writes as $write) {
            try {
                $this->assets->writeAltText($write->unit->itemId, $languageId, $write->value);
                $results[$write->unit->unitId] = null;
            } catch (ServiceException $e) {
                $results[$write->unit->unitId] = match ($e->getCode()) {
                    Response::HTTP_FORBIDDEN => TranslationRefusal::NO_RIGHT,
                    Response::HTTP_NOT_FOUND => TranslationRefusal::NOT_FOUND,
                    Response::HTTP_BAD_REQUEST => TranslationRefusal::INVALID_VALUE,
                    default => throw $e,
                };
            }
        }

        return $results;
    }
}
