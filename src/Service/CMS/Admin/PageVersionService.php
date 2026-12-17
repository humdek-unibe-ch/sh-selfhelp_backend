<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\Page;
use App\Exception\ServiceException;
use App\Plugin\Event\Domain\PagePublishedEvent;
use App\Plugin\Event\Domain\PluginDomainEventDispatcher;
use App\Repository\PageRepository;
use App\Repository\StylesFieldRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Core\UserContextAwareService;
use App\Service\Revision\ActorKind;
use App\Service\Revision\Kind\PageRevisionAdapter;
use App\Service\Revision\RevisionDraft;
use App\Service\Revision\RevisionJournal;
use App\Service\Revision\RevisionTraceResolver;
use App\Service\Sync\ChangeNoticeService;
use App\Util\JsonNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Jfcherng\Diff\DiffHelper;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publishing a page, and the versions that come of it.
 *
 * A page has a DRAFT (the rows the editor changes) and, once published, a live COPY: `pages.published_json` (the
 * snapshot, contract C15 `bound_items` included) and `pages.published_version` (the journal version the copy was
 * taken from). Visitors, menus, forms and search read only those two columns, never the journal (rule 5.6b).
 *
 * The versions are revisions of kind `page` in the journal ({@see RevisionJournal}): publishing writes one (the
 * whole snapshot, a name, the publish time) and the copy in the same transaction. The version id of this service
 * and of the admin API is that revision's version number, so `page:<id>@v<n>` (contract C19) and the version id
 * are the same number. Everything that lists, compares, publishes again or deletes a version reads the journal:
 *  - publishing an older version copies its snapshot into the live copy (no new revision, the transaction log
 *    records who and when);
 *  - unpublishing empties the copy, so the page serves its draft again, and writes an `unpublish` revision;
 *  - restoring a version into the draft is not done here: it writes the draft only ({@see SectionExportImportService});
 *  - "deleting" a version takes it out of the list (`hidden_at`); the revision and every record that names it stay.
 */
class PageVersionService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly TransactionService $transactionService,
        private readonly RevisionJournal $journal,
        private readonly RevisionTraceResolver $traces,
        private readonly PageSnapshotBuilder $snapshots,
        private readonly CmsPreferenceService $cmsPreferenceService,
        private readonly CacheService $cache,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly ChangeNoticeService $notices,
        private readonly PluginDomainEventDispatcher $pluginEvents,
        private readonly StylesFieldRepository $stylesFieldRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Publish the page as its draft is now: write the next `page` revision and the live copy in one transaction.
     *
     * @param array<string, mixed>|null $metadata what the publisher adds to the version (stored with it)
     * @param int|null $languageId not used any more (a version always holds every language); kept for the callers
     * @throws ServiceException 403 without the update grant on the page, 404 when the page does not exist or is deleted
     */
    public function createAndPublishVersion(
        int $pageId,
        ?string $versionName = null,
        ?array $metadata = null,
        ?int $languageId = null,
    ): PageVersionInfo {
        // Publishing needs the update grant on this page, besides the route permission.
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        return $this->publishDraft($pageId, $versionName, $metadata, LookupService::DATA_REVISION_SOURCES_ADMIN, true, null);
    }

    /**
     * Publish a page as the platform itself: a system page after a migration run (F140). Nobody is signed in, so no
     * grant is checked; the revision names the platform (`system`) as its actor and the door `system`.
     *
     * @throws ServiceException 404 when the page does not exist or is deleted
     */
    public function publishAsSystem(int $pageId, string $versionName): PageVersionInfo
    {
        return $this->publishDraft($pageId, $versionName, null, LookupService::DATA_REVISION_SOURCES_SYSTEM, false, ActorKind::System);
    }

    /**
     * Write the next `page` revision from the draft as it is now and the live copy, in one transaction.
     *
     * @param array<string, mixed>|null $metadata
     */
    private function publishDraft(
        int $pageId,
        ?string $versionName,
        ?array $metadata,
        string $source,
        bool $interactive,
        ?ActorKind $actorKind,
    ): PageVersionInfo {
        try {
            $this->entityManager->beginTransaction();

            $page = $this->lockedPage($pageId);

            // The RAW page structure with ALL languages (dynamic elements are re-run when it is served) and what it is bound to
            $snapshot = $this->snapshots->build($pageId);
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                $source === LookupService::DATA_REVISION_SOURCES_SYSTEM
                    ? LookupService::TRANSACTION_BY_BY_SYSTEM
                    : LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                false,
                "Published page '{$page->getKeyword()}'"
            );

            $now = $this->utcNow();
            $adapter = new PageRevisionAdapter($this->snapshots);
            $trace = $this->traces->forWrite($source, $interactive, $actorKind);
            $version = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId) + 1;
            $this->journal->appendSnapshot(
                new RevisionDraft(
                    PageRevisionAdapter::KIND,
                    $pageId,
                    $adapter->scopeKey($pageId),
                    $version,
                    LookupService::DATA_REVISION_OPERATIONS_PUBLISH,
                    $source,
                    $trace,
                    null,
                    $transaction->getId(),
                    null,
                    null,
                    null,
                    null,
                    null,
                    $versionName,
                    $now,
                ),
                PageSnapshotParts::forSnapshot($snapshot, $metadata),
            );

            $page->setPublishedCopy($json, $version);
            $this->entityManager->persist($page);
            $this->entityManager->flush();

            $this->entityManager->commit();
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText('failed_publish_version', 'Failed to publish version: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->afterPublishedChange($pageId, $version);

        return new PageVersionInfo(
            $pageId,
            $version,
            $versionName,
            $now,
            $now,
            $trace->userId === null ? null : ['id' => $trace->userId, 'name' => null],
            $metadata,
        );
    }

    /**
     * Publish an older version again: its snapshot becomes the live copy. No new revision is written (the version
     * already exists); the transaction log records who moved the copy and when.
     *
     * @throws ServiceException 403 without the update grant, 404 when the page or the version does not exist, 400 when it is hidden
     */
    public function publishVersion(int $pageId, int $versionId): PageVersionInfo
    {
        // Publishing needs the update grant on this page, besides the route permission.
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        try {
            $this->entityManager->beginTransaction();

            $page = $this->lockedPage($pageId);
            $info = $this->getVersion($pageId, $versionId);
            $snapshot = $this->versionSnapshot($pageId, $versionId);

            $page->setPublishedCopy(
                json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                $versionId,
            );
            $this->entityManager->persist($page);
            $this->entityManager->flush();

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                false,
                "Published version {$versionId} for page '{$page->getKeyword()}'"
            );

            $this->entityManager->commit();
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText('failed_publish_version', 'Failed to publish version: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->afterPublishedChange($pageId, $versionId);

        $now = $this->utcNow();

        return new PageVersionInfo($info->pageId, $info->version, $info->name, $info->createdAt, $now, $info->createdBy, $info->metadata);
    }

    /**
     * Unpublish: empty the live copy, so the page serves its draft again, and write an `unpublish` revision.
     *
     * @throws ServiceException 403 without the update grant, 404 when the page does not exist or is deleted
     */
    public function unpublishPage(int $pageId): void
    {
        // Unpublishing needs the update grant on this page, besides the route permission.
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        try {
            $this->entityManager->beginTransaction();

            $page = $this->lockedPage($pageId);
            $wasPublished = $page->isPublished();
            $publishedVersion = $page->getPublishedVersion();

            $page->setPublishedCopy(null, null);
            $this->entityManager->persist($page);
            $this->entityManager->flush();

            $transaction = $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                false,
                "Unpublished page '{$page->getKeyword()}' - reverted to draft mode"
            );

            if ($wasPublished && $publishedVersion !== null) {
                $this->writeUnpublishRevision($pageId, $publishedVersion, $transaction->getId());
            }

            $this->entityManager->commit();
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText('failed_unpublish_page', 'Failed to unpublish page: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->invalidatePublishedSettingsCaches($pageId);
    }

    /**
     * The version number the page serves now (the live copy), null when it serves its draft.
     *
     * @throws ServiceException 404 when the page does not exist or is deleted
     */
    public function getPublishedVersionNumber(int $pageId): ?int
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound("Page with ID {$pageId} not found");
        }

        return $page->getPublishedVersion();
    }

    /**
     * The version the page serves now, null when it serves its draft.
     *
     * @throws ServiceException 404 when the page does not exist or is deleted
     */
    public function getPublishedVersion(int $pageId): ?PageVersionInfo
    {
        $number = $this->getPublishedVersionNumber($pageId);

        return $number === null ? null : $this->getVersion($pageId, $number);
    }

    /**
     * One published version of the page.
     *
     * @throws ServiceException 404 when the page has no such version (or it is not a publish)
     */
    public function getVersion(int $pageId, int $versionId): PageVersionInfo
    {
        $header = $this->journal->header(PageRevisionAdapter::KIND, $pageId, $versionId);
        if (($header['operation'] ?? null) !== LookupService::DATA_REVISION_OPERATIONS_PUBLISH) {
            $this->throwNotFound("Version with ID {$versionId} not found");
        }

        return PageVersionInfo::fromHeader($pageId, $header, $this->metadataOf($pageId, $versionId), $this->utcNow());
    }

    /**
     * The snapshot a version holds (`page`, `bound_items`, `bound_assets`).
     *
     * @return array<string, mixed>
     * @throws ServiceException 404 when the page has no such version
     */
    public function getVersionSnapshot(int $pageId, int $versionId): array
    {
        $this->getVersion($pageId, $versionId);

        return $this->versionSnapshot($pageId, $versionId);
    }

    /**
     * The page's versions, newest first (the hidden ones are left out), with the paging the API shows.
     *
     * @return array{versions: list<array<string, mixed>>, total_count: int, limit: int, offset: int, has_unpublished_changes: bool}
     * @throws ServiceException 404 when the page does not exist, 403 without the read grant on the page
     */
    public function getVersionHistory(int $pageId, int $limit = 10, int $offset = 0): array
    {
        $this->assertCanReadPage($pageId);

        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $found = $this->journal->headers(
            PageRevisionAdapter::KIND,
            $pageId,
            [LookupService::DATA_REVISION_OPERATIONS_PUBLISH],
            false,
            $limit,
            $offset,
        );

        // Convert to the CMS timezone for display
        $cmsTimezone = new \DateTimeZone($this->cmsPreferenceService->getDefaultTimezoneCode());
        $versions = [];
        foreach ($found['items'] as $header) {
            $info = PageVersionInfo::fromHeader($pageId, $header, $this->metadataOf($pageId, $this->asInt($header['version'] ?? 0)), $this->utcNow());
            $versions[] = [
                'id' => $info->id(),
                'page_id' => $pageId,
                'version_number' => $info->version,
                'version_name' => $info->name,
                'created_at' => $info->createdAt->setTimezone($cmsTimezone)->format('Y-m-d H:i:s'),
                'published_at' => $info->publishedAt?->setTimezone($cmsTimezone)->format('Y-m-d H:i:s'),
                'created_by' => $info->createdBy['id'] ?? null,
                'is_published' => $info->isPublished(),
                'metadata' => $info->metadata,
            ];
        }

        return [
            'versions' => $versions,
            'total_count' => $found['total'],
            'limit' => $limit,
            'offset' => $offset,
            'has_unpublished_changes' => $this->hasUnpublishedChanges($pageId),
        ];
    }

    /**
     * The caller's read grant on the page, besides the route permission: reading a page's versions shows the page's
     * content, so it needs what reading the page needs (rule 4, route permission AND the grant on the item; the
     * superuser and the admin role pass). Every caller-facing read of versions checks it; internal readers (the
     * section export, which checks the page itself, and the system publisher) do not.
     *
     * @throws ServiceException 404 when the page does not exist, 403 without the read grant
     */
    public function assertCanReadPage(int $pageId): void
    {
        $this->userContextAwareService->checkAdminAccessById($pageId, 'select');
    }

    /**
     * Does the draft differ from what the page serves? Read from the live copy and the draft rows, never the journal.
     * A page that is not published always has unpublished changes.
     */
    public function hasUnpublishedChanges(int $pageId): bool
    {
        try {
            $page = $this->pageRepository->find($pageId);
            if (!$page) {
                $this->throwNotFound("Page with ID {$pageId} not found");
            }

            $published = $page->getPublishedSnapshot();
            if ($published === null) {
                return true;
            }

            return $this->generateStructureHash($this->snapshots->buildPage($pageId))
                !== $this->generateStructureHash(['page' => is_array($published['page'] ?? null) ? $published['page'] : []]);
        } catch (\Exception $e) {
            // Whatever goes wrong, assume there are changes (fail-safe)
            return true;
        }
    }

    /**
     * Compare two versions of a page.
     *
     * @param string $format unified, side_by_side, json_patch or summary
     * @param bool $includePageJson also return both page structures and the styles' field info (see addComparisonStructures)
     * @return array<string, mixed>
     * @throws ServiceException 404 when the page lacks one of the versions, 403 without the read grant on the page
     */
    public function compareVersions(int $pageId, int $versionId1, int $versionId2, string $format = 'unified', bool $includePageJson = false): array
    {
        $this->assertCanReadPage($pageId);
        $version1 = $this->getVersion($pageId, $versionId1);
        $version2 = $this->getVersion($pageId, $versionId2);

        $json1 = $this->pageStructureOf($pageId, $versionId1);
        $json2 = $this->pageStructureOf($pageId, $versionId2);

        $normalized1 = JsonNormalizer::normalize($json1);
        $normalized2 = JsonNormalizer::normalize($json2);

        $result = [
            'version1' => [
                'id' => $version1->id(),
                'version_number' => $version1->version,
                'version_name' => $version1->name,
                'created_at' => $version1->createdAt->format('Y-m-d H:i:s'),
            ],
            'version2' => [
                'id' => $version2->id(),
                'version_number' => $version2->version,
                'version_name' => $version2->name,
                'created_at' => $version2->createdAt->format('Y-m-d H:i:s'),
            ],
            'format' => $format,
        ];

        $result['diff'] = $this->diff($format, $normalized1, $normalized2, $json1, $json2);

        if ($includePageJson) {
            $this->addComparisonStructures($result, 'version1', $json1, 'version2', $json2);
        }

        return $result;
    }

    /**
     * Compare the page's draft with one of its versions (what changed since that version was published).
     *
     * @param string $format unified, side_by_side, json_patch or summary
     * @param bool $includePageJson also return both page structures and the styles' field info (see addComparisonStructures)
     * @return array<string, mixed>
     * @throws ServiceException 404 when the page or the version does not exist, 403 without the read grant on the page
     */
    public function compareDraftWithVersion(int $pageId, int $versionId, string $format = 'side_by_side', bool $includePageJson = false): array
    {
        $this->assertCanReadPage($pageId);
        $draftJson = $this->snapshots->buildPage($pageId);
        $version = $this->getVersion($pageId, $versionId);
        $versionJson = $this->pageStructureOf($pageId, $versionId);

        // Keys are sorted so a different property order does not show as a change
        $normalizedDraft = JsonNormalizer::normalize($draftJson, JSON_PRETTY_PRINT);
        $normalizedVersion = JsonNormalizer::normalize($versionJson, JSON_PRETTY_PRINT);

        $result = [
            'draft' => [
                'id_pages' => $pageId,
                'keyword' => $draftJson['page']['keyword'] ?? null,
                'url' => $draftJson['page']['url'] ?? null,
                'updated_at' => $this->utcNow()->format('Y-m-d H:i:s'),
            ],
            'published_version' => [
                'id' => $version->id(),
                'version_number' => $version->version,
                'version_name' => $version->name,
                'published_at' => $version->publishedAt?->format('Y-m-d H:i:s'),
            ],
            'format' => $format,
        ];

        $result['diff'] = $this->diff($format, $normalizedVersion, $normalizedDraft, $versionJson, $draftJson);

        if ($includePageJson) {
            $this->addComparisonStructures($result, 'published_version', $versionJson, 'draft', $draftJson);
        }

        return $result;
    }

    /**
     * Adds both page structures (the format a version stores) and, under
     * `field_info`, the editor title and field type of every field of the
     * styles they use, so the admin can describe a change in the words of the
     * section inspector instead of showing a text diff.
     *
     * @param array<string, mixed> $result Comparison result, extended in place
     * @param array<string, mixed> $olderJson
     * @param array<string, mixed> $newerJson
     */
    private function addComparisonStructures(array &$result, string $olderKey, array $olderJson, string $newerKey, array $newerJson): void
    {
        foreach ([$olderKey => $olderJson, $newerKey => $newerJson] as $key => $json) {
            $entry = is_array($result[$key] ?? null) ? $result[$key] : [];
            $entry['page_json'] = $json;
            $result[$key] = $entry;
        }

        $styleNames = [];
        $collect = function (mixed $sections) use (&$collect, &$styleNames): void {
            if (!is_array($sections)) {
                return;
            }
            foreach ($sections as $section) {
                if (!is_array($section)) {
                    continue;
                }
                if (is_string($section['style_name'] ?? null)) {
                    $styleNames[$section['style_name']] = true;
                }
                $collect($section['children'] ?? null);
            }
        };
        foreach ([$olderJson, $newerJson] as $json) {
            $page = is_array($json['page'] ?? null) ? $json['page'] : [];
            $collect($page['sections'] ?? null);
        }

        $result['field_info'] = (object) $this->stylesFieldRepository->findFieldInfoByStyleNames(array_keys($styleNames));
    }

    /**
     * "Delete" a version: take it out of the list. The revision, its values and every record that names it
     * (`content_ref page:<id>@v<n>`) stay, so the reference still resolves. The version the page serves cannot be
     * deleted.
     *
     * @throws ServiceException 403 without the update grant, 404 when the version does not exist, 400 when it is the live one
     */
    public function deleteVersion(int $pageId, int $versionId): void
    {
        // Deleting a version changes the page's history: it needs the update grant on the page.
        $this->userContextAwareService->checkAdminAccessById($pageId, 'update');

        try {
            $this->entityManager->beginTransaction();

            $page = $this->lockedPage($pageId);
            $info = $this->getVersion($pageId, $versionId);

            if ($page->getPublishedVersion() === $versionId) {
                $this->throwBadRequest('Cannot delete the currently published version. Unpublish it first.');
            }

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_DELETE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                false,
                "Deleted version {$info->version} for page '{$page->getKeyword()}'"
            );

            if (!$this->journal->hide(PageRevisionAdapter::KIND, $pageId, $versionId)) {
                $this->throwNotFound("Version with ID {$versionId} not found");
            }

            $this->entityManager->commit();
        } catch (ServiceException $e) {
            $this->rollbackQuietly();
            throw $e;
        } catch (\Throwable $e) {
            $this->rollbackQuietly();
            throw ServiceException::withText('failed_delete_version', 'Failed to delete version: ' . $e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Drop every cache that holds published page content, the menu and the live-sync notice (after a publish or an unpublish).
     */
    public function invalidatePublishedSettingsCaches(int $pageId): void
    {
        $this->cache->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId);
        $this->cache->withCategory(CacheService::CATEGORY_PAGES)->invalidateAllListsInCategory();
        $this->navigationCacheInvalidator->invalidateForPage($pageId);

        // Live sync: the published page and the menu changed for everyone who may see the page.
        $this->notices->pagePublishedChanged($pageId);
    }

    /**
     * Caches, live sync and plugin listeners hear about a published page once it is committed (C24).
     */
    private function afterPublishedChange(int $pageId, int $version): void
    {
        $this->invalidatePublishedSettingsCaches($pageId);

        // Never when a surrounding transaction rolls back; unpublishing sends nothing.
        $this->pluginEvents->dispatchAfterCommit(new PagePublishedEvent($pageId, $version));
    }

    /**
     * The page, locked for the rest of the transaction (two publishers of one page queue up).
     */
    private function lockedPage(int $pageId): Page
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound("Page with ID {$pageId} not found");
        }
        $this->entityManager->getConnection()->executeQuery('SELECT id FROM pages WHERE id = :id FOR UPDATE', ['id' => $pageId])->fetchAllAssociative();
        $this->entityManager->refresh($page);

        return $page;
    }

    /**
     * The `unpublish` revision: the content does not change, so it holds no part (at a checkpoint number it
     * holds the state, which is the one of the version that was live).
     */
    private function writeUnpublishRevision(int $pageId, int $liveVersion, ?int $transactionId): void
    {
        $adapter = new PageRevisionAdapter($this->snapshots);
        $version = $this->journal->currentVersion(PageRevisionAdapter::KIND, $pageId) + 1;
        $state = $version % RevisionJournal::CHECKPOINT_EVERY === 0
            ? $this->journal->stateAt(PageRevisionAdapter::KIND, $pageId, $version - 1)
            : null;

        $this->journal->append(
            new RevisionDraft(
                PageRevisionAdapter::KIND,
                $pageId,
                $adapter->scopeKey($pageId),
                $version,
                LookupService::DATA_REVISION_OPERATIONS_UNPUBLISH,
                LookupService::DATA_REVISION_SOURCES_ADMIN,
                $this->traces->forWrite(LookupService::DATA_REVISION_SOURCES_ADMIN, true),
                null,
                $transactionId,
                null,
                null,
                null,
                null,
                null,
                "Unpublished version {$liveVersion}",
            ),
            [],
            $state,
        );
    }

    /**
     * @return array<string, mixed> the snapshot a version holds
     */
    private function versionSnapshot(int $pageId, int $versionId): array
    {
        return PageSnapshotParts::join($this->journal->snapshotParts(PageRevisionAdapter::KIND, $pageId, $versionId));
    }

    /**
     * @return array{page: array<string, mixed>} the page part of a version (what the comparisons work on)
     */
    private function pageStructureOf(int $pageId, int $versionId): array
    {
        $snapshot = $this->versionSnapshot($pageId, $versionId);

        return ['page' => is_array($snapshot['page'] ?? null) ? PageSnapshotParts::asMap($snapshot['page']) : []];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function metadataOf(int $pageId, int $versionId): ?array
    {
        return PageSnapshotParts::metadataOf(
            $this->journal->snapshotParts(PageRevisionAdapter::KIND, $pageId, $versionId, [PageSnapshotParts::PATH_METADATA]),
        );
    }

    /**
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     * @return mixed the diff in the requested format
     */
    private function diff(string $format, string $normalizedLeft, string $normalizedRight, array $left, array $right): mixed
    {
        switch ($format) {
            case 'side_by_side':
                return DiffHelper::calculate($normalizedLeft, $normalizedRight, 'SideBySide', ['detailLevel' => 'word']);

            case 'json_patch':
                return $this->createJsonPatch($left, $right);

            case 'summary':
                return JsonNormalizer::getDifferenceSummary($left, $right);

            case 'unified':
            default:
                return DiffHelper::calculate($normalizedLeft, $normalizedRight, 'Unified', ['detailLevel' => 'line']);
        }
    }

    /**
     * Create JSON Patch (RFC 6902) from two JSON structures.
     *
     * @param array<string, mixed> $json1
     * @param array<string, mixed> $json2
     * @return list<array<string, mixed>>
     */
    private function createJsonPatch(array $json1, array $json2): array
    {
        $operations = [];
        $summary = JsonNormalizer::getDifferenceSummary($json1, $json2);
        $changes = $summary['changes'];

        foreach ($changes as $change) {
            $path = '/' . str_replace('.', '/', $this->asString($change['path'] ?? ''));

            switch ($this->asString($change['type'] ?? '')) {
                case 'addition':
                    $operations[] = ['op' => 'add', 'path' => $path, 'value' => $change['value'] ?? null];
                    break;

                case 'removal':
                    $operations[] = ['op' => 'remove', 'path' => $path];
                    break;

                case 'value_change':
                    $operations[] = ['op' => 'replace', 'path' => $path, 'value' => $change['new_value'] ?? null];
                    break;
            }
        }

        return $operations;
    }

    /**
     * @param array<string, mixed> $pageStructure
     */
    private function generateStructureHash(array $pageStructure): string
    {
        // Keys are sorted first so identical content with another property order hashes the same
        $normalizedJson = JsonNormalizer::normalize($pageStructure, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // MD5 for speed (collision resistance is not needed here)
        return md5($normalizedJson);
    }

    private function rollbackQuietly(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $this->entityManager->rollback();
        }
    }

    private function utcNow(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
    }
}
