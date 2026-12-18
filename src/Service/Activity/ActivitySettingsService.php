<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Entity\Field;
use App\Entity\Page;
use App\Entity\PageKind;
use App\Exception\ServiceException;
use App\Repository\PageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Frontend\PageTextReader;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Service\Core\LookupService;
use App\Service\Core\TransactionService;
use App\Service\Revision\Kind\SettingsPageRevisionAdapter;
use App\Service\Revision\RevisionHistoryService;
use App\Service\Revision\RevisionRecorder;
use App\Service\Revision\RevisionWrite;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Sync\ChangeNoticeService;
use App\Service\Text\PropertyStore;
use App\Util\DeletedFilter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads and writes the activity settings page, like {@see \App\Service\CMS\CmsPreferenceService}
 * reads the CMS preferences page: properties, cached under `cms_preferences`.
 */
class ActivitySettingsService extends BaseService
{
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly CacheService $cache,
        private readonly PropertyStore $properties,
        private readonly EntityManagerInterface $entityManager,
        private readonly RevisionRecorder $recorder,
        private readonly SettingsPageRevisionAdapter $settingsPageAdapter,
        private readonly TransactionService $transactionService,
        private readonly ChangeNoticeService $notices,
        private readonly DataAccessSecurityService $dataAccess,
        private readonly LookupService $lookupService,
        private readonly PageTextReader $pageTexts,
        private readonly TranslationResolver $translations,
        private readonly RevisionHistoryService $revisionHistory,
    ) {
    }

    public function current(): ActivitySettings
    {
        $page = $this->settingsPage();
        if ($page === null) {
            return ActivitySettings::defaults();
        }

        $pageId = (int) $page->getId();
        /** @var array<string, string> $stored */
        $stored = $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->getItem('activity_settings', function () use ($pageId): array {
                return $this->properties->ofPages([$pageId], ActivitySettings::NAMES)[$pageId] ?? [];
            });

        return ActivitySettings::fromStored($stored);
    }

    /**
     * @param array<string, mixed> $changes a subset of the eight settings
     */
    public function update(array $changes, int $actorId): ActivitySettings
    {
        $page = $this->settingsPage();
        if ($page === null) {
            throw ServiceException::withText(
                'activity_settings_not_found',
                'Activity settings page not found',
                Response::HTTP_NOT_FOUND,
            );
        }

        $pageId = (int) $page->getId();
        $before = $this->current();
        $after = $before->withChanges($changes);

        $this->entityManager->beginTransaction();
        try {
            $this->recorder->around(
                $this->settingsPageAdapter,
                $pageId,
                new RevisionWrite(),
                function () use ($pageId, $before, $after): void {
                    $this->writeChanged($pageId, $before, $after);
                    $this->entityManager->flush();
                },
            );

            $this->transactionService->logTransaction(
                LookupService::TRANSACTION_TYPES_UPDATE,
                LookupService::TRANSACTION_BY_BY_USER,
                'pages',
                $pageId,
                (object) ['old' => $before->toArray(), 'new' => $after->toArray(), 'actor' => $actorId],
                'Activity settings updated',
            );

            $this->entityManager->commit();
        } catch (\Throwable $e) {
            if ($this->entityManager->getConnection()->isTransactionActive()) {
                $this->entityManager->rollback();
            }
            throw $e;
        }

        $this->cache->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)->invalidateCategory();
        $this->cache->withCategory(CacheService::CATEGORY_USERS)->invalidateCategory();
        $this->notices->activitySettingsChanged();

        return $this->current();
    }

    /**
     * @return array<string, mixed>
     */
    public function history(int $page, int $pageSize): array
    {
        $settingsPage = $this->settingsPage();
        if ($settingsPage === null) {
            throw ServiceException::withText(
                'activity_settings_not_found',
                'Activity settings page not found',
                Response::HTTP_NOT_FOUND,
            );
        }

        return $this->revisionHistory->page(SettingsPageRevisionAdapter::KIND, (int) $settingsPage->getId(), $page, $pageSize);
    }

    /**
     * Live content pages the caller may read, each with whether layer 4 tracks it.
     *
     * @return list<array{id: int, keyword: string, title: string, tracked: bool}>
     */
    public function pagesForSetup(int $callerId): array
    {
        $settings = $this->current();
        $pagesTypeId = (int) $this->lookupService->getLookupIdByCode(
            LookupService::RESOURCE_TYPES,
            LookupService::RESOURCE_TYPES_PAGES,
        );
        $chain = $this->translations->chain($this->translations->effectiveDefaultLanguageId());

        $readable = [];
        foreach ($this->pageRepository->list(DeletedFilter::Exclude) as $page) {
            if ($page->getKind() !== PageKind::Content) {
                continue;
            }
            $pageId = (int) $page->getId();
            if ($pagesTypeId > 0 && !$this->dataAccess->hasPermission(
                $callerId,
                LookupService::RESOURCE_TYPES_PAGES,
                $pageId,
                DataAccessSecurityService::PERMISSION_READ,
            )) {
                continue;
            }
            $readable[] = $page;
        }

        $ids = array_map(static fn (Page $page): int => (int) $page->getId(), $readable);
        $titles = $ids === [] ? [] : $this->pageTexts->draftPageTitles($ids, $chain);

        $out = [];
        foreach ($readable as $page) {
            $pageId = (int) $page->getId();
            $keyword = (string) $page->getKeyword();
            $title = $titles[$pageId]['title'] ?? $keyword;
            $out[] = [
                'id' => $pageId,
                'keyword' => $keyword,
                'title' => $title,
                'tracked' => $settings->tracksPage($pageId),
            ];
        }

        return $out;
    }

    private function settingsPage(): ?Page
    {
        $page = $this->pageRepository->findOneBy(['keyword' => ActivitySettings::PAGE_KEYWORD]);

        return $page instanceof Page ? $page : null;
    }

    private function writeChanged(int $pageId, ActivitySettings $before, ActivitySettings $after): void
    {
        foreach (ActivitySettings::NAMES as $name) {
            $new = $after->storedValue($name);
            if ($new === $before->storedValue($name)) {
                continue;
            }
            $field = $this->entityManager->getRepository(Field::class)->findOneBy(['name' => $name]);
            if (!$field instanceof Field || $field->getId() === null) {
                throw ServiceException::withText(
                    'activity_settings_invalid',
                    sprintf('Activity setting field "%s" is missing.', $name),
                );
            }
            $this->properties->writePage($pageId, (int) $field->getId(), $new);
        }
    }
}
