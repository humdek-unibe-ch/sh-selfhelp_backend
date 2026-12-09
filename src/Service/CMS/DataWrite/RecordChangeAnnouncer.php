<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\DataWrite;

use App\Entity\DataTable;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Plugin\Event\Domain\RecordSavedEvent;
use App\Service\Cache\Core\CacheService;
use App\Service\Sync\ChangeNoticeService;
use Psr\Log\LoggerInterface;

/**
 * What a stored record change tells the rest of the platform: the plugin domain
 * events (delivered after the outermost commit), the cache of the table and the
 * live-sync notice. Every write path (save, delete, restore, exclude) calls it
 * after its change is stored.
 */
class RecordChangeAnnouncer
{
    public function __construct(
        private readonly CacheService $cache,
        private readonly LoggerInterface $logger,
        private readonly ChangeNoticeService $notices,
        private readonly PluginDomainEventDispatcher $domainEvents,
    ) {
    }

    /**
     * Tell the plugins that listen that a record was saved (domain event `record.saved`, contract C24).
     *
     * @param string|null $recordRef which version of the record this event belongs to (`record:<id>@v<n>`, C26)
     */
    public function announceRecordSaved(DataTable $dataTable, int $recordId, ?int $ownerUserId, string $triggerCode, ?string $contentRef, ?string $recordRef = null): void
    {
        $this->announce(new RecordSavedEvent((int) $dataTable->getId(), $recordId, $ownerUserId, $triggerCode, $contentRef, $recordRef));
    }

    /**
     * Hand a domain event to the dispatcher, which delivers it when the outermost transaction commits and never when it
     * rolls back. The change is already stored here, so whatever goes wrong with the delivery is logged and never fails the write.
     */
    public function announce(object $event): void
    {
        try {
            $this->domainEvents->dispatchAfterCommit($event);
        } catch (\Throwable $e) {
            $this->logger->error('A plugin domain event could not be dispatched; the stored change is not affected.', [
                'event' => $event::class,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Invalidate cache selectively based on data table current_user configurations
     *
     * @param DataTable $dataTable The data table entity
     * @param int|null $userId The user ID (null for guest users)
     * @param int|null $ownerId The owner of the record that changed (live-sync notice), defaults to the acting user
     */
    public function invalidateDataTableCache(DataTable $dataTable, ?int $userId, ?int $ownerId = null): void
    {
        // Always invalidate data table lists (this affects data table metadata)
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateAllListsInCategory();

        // Always invalidate the data-table entity scope. Every read in
        // DataTableRepository scopes its cache by the data_table id, so
        // bumping that scope's generation counter is the only reliable
        // way to invalidate plugin-owned data tables (and every per-user
        // form_record / page read that carries the same table scope).
        // Do not also bump the writer's user scope (F269): that only rebuilt
        // their profile, groups and ACL entries; the table scope already
        // covers the current_user reads.
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId());

        // Additionally invalidate form-record cache for this data table and user
        $this->invalidateFormRecordCache($dataTable, $userId);

        // Live sync: write, cache clear and notice belong together. The notice names the
        // table only; the owner, the editors of the table and the viewers of pages that
        // show it to everybody learn of it (own records stay with their owner).
        $this->notices->tableChanged((int) $dataTable->getId(), $ownerId ?? $userId);
    }

    /**
     * Invalidate form-record cache for a specific data table and user
     *
     * @param DataTable $dataTable The data table entity
     * @param int|null $userId The user ID
     */
    private function invalidateFormRecordCache(DataTable $dataTable, ?int $userId): void
    {
        if (!$userId) {
            return; // No user, no form record cache to invalidate
        }

        // Invalidate the specific form-record cache entry
        $this->cache
            ->withCategory(CacheService::CATEGORY_DATA_TABLES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_DATA_TABLE, (int) $dataTable->getId())
            ->withEntityScope(CacheService::ENTITY_SCOPE_USER, $userId)
            ->invalidateItem("form_record_data_{$dataTable->getName()}_{$userId}");
    }
}
