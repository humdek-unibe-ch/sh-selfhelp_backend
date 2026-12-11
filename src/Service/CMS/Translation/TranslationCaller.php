<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use App\Repository\RoleDataAccessRepository;
use App\Service\Core\LookupService;
use App\Service\Security\CallerHoldingsService;
use App\Service\Security\DataAccessSecurityService;

/**
 * What the caller of a Translations route holds, read once per request (contract C8): the permission names and the
 * grant bits per item. The superuser holds everything. The kind adapters ask it; they never read a grant per item
 * from the database.
 */
final class TranslationCaller
{
    /** @var array<string, array<int, int>> resource type code => item id => grant bits (a role's bits ORed) */
    private array $grantsByType = [];

    public function __construct(
        public readonly int $userId,
        private readonly CallerHoldingsService $holdings,
        private readonly RoleDataAccessRepository $grants,
        private readonly LookupService $lookups,
        /** @var array<string, array{read: bool, update: bool}> kind => whether the caller holds a right that opens it */
        private readonly array $kindRights = [],
    ) {
    }

    /** Whether the caller holds a right that lets them list and export the units of a kind ({@see TranslationAccess}). */
    public function readsKind(string $kind): bool
    {
        return $this->kindRights[$kind]['read'] ?? false;
    }

    /** Whether the caller holds a right that lets them save and import the units of a kind ({@see TranslationAccess}). */
    public function updatesKind(string $kind): bool
    {
        return $this->kindRights[$kind]['update'] ?? false;
    }

    public function isSuperuser(): bool
    {
        return $this->holdings->isSuperuser($this->userId);
    }


    /**
     * The ids of the items of a resource type the caller holds the grant bit on, or null for the superuser (no
     * restriction). One query per resource type and request.
     *
     * @return list<int>|null
     */
    public function idsWithBit(string $resourceTypeCode, int $bit): ?array
    {
        if ($this->isSuperuser()) {
            return null;
        }
        $ids = [];
        foreach ($this->grantMap($resourceTypeCode) as $itemId => $bits) {
            if (($bits & $bit) === $bit) {
                $ids[] = $itemId;
            }
        }
        sort($ids);

        return $ids;
    }

    /** Whether the caller holds the grant bit on one item (the superuser always does). */
    public function holdsBit(string $resourceTypeCode, int $itemId, int $bit): bool
    {
        if ($this->isSuperuser()) {
            return true;
        }

        return (($this->grantMap($resourceTypeCode)[$itemId] ?? 0) & $bit) === $bit;
    }

    public function mayRead(string $resourceTypeCode, int $itemId): bool
    {
        return $this->holdsBit($resourceTypeCode, $itemId, DataAccessSecurityService::PERMISSION_READ);
    }

    public function mayUpdate(string $resourceTypeCode, int $itemId): bool
    {
        return $this->holdsBit($resourceTypeCode, $itemId, DataAccessSecurityService::PERMISSION_UPDATE);
    }

    /**
     * @return array<int, int>
     */
    private function grantMap(string $resourceTypeCode): array
    {
        if (!isset($this->grantsByType[$resourceTypeCode])) {
            $typeId = $this->lookups->getLookupIdByCode(LookupService::RESOURCE_TYPES, $resourceTypeCode);
            $this->grantsByType[$resourceTypeCode] = $typeId === null
                ? []
                : $this->grants->getUserPermissionsForResources($this->userId, $typeId);
        }

        return $this->grantsByType[$resourceTypeCode];
    }
}
