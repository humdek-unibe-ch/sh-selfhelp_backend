<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Service\CMS\Admin;

use App\Entity\Field;
use App\Entity\Language;
use App\Entity\Page;
use App\Entity\PageTypeField;
use App\Exception\ServiceException;
use App\Service\CMS\Admin\Traits\FieldValidatorTrait;
use App\Service\CMS\CmsPreferenceService;
use App\Service\CMS\NavigationAssignmentService;
use App\Service\CMS\NavigationCacheInvalidator;
use App\Service\Core\BaseService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\UserContextAwareService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\PropertyStore;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Service for handling page field operations
 */
class PageFieldService extends BaseService
{
    use FieldValidatorTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CacheService $cache,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly \App\Repository\PageRepository $pageRepository,
        private readonly PageRouteService $pageRouteService,
        private readonly NavigationCacheInvalidator $navigationCacheInvalidator,
        private readonly NavigationAssignmentService $navigationAssignmentService,
        private readonly TextStore $texts,
        private readonly PropertyStore $properties,
        private readonly FieldValueStore $fieldValues,
    ) {
    }

    /**
     * Get page with its fields and translations
     * 
     * @param int $pageId The page ID
     * @return array<string, mixed> The page with its fields and translations
     * @throws ServiceException If page not found or access denied
     */
    public function getPageWithFields(int $pageId): array
    {
        $page = $this->pageRepository->find($pageId);
        if (!$page) {
            $this->throwNotFound('Page not found');
        }
        // Try to get from cache first
        $cacheKey = "page_with_fields_{$page->getId()}";

        return $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId())
            ->getItem(
                $cacheKey,
                function () use ($pageId) {
                    return $this->fetchPageWithFieldsFromDatabase($pageId);
                }
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchPageWithFieldsFromDatabase(int $pageId): array
    {
        $page = $this->pageRepository->find($pageId);

        if (!$page) {
            $this->throwNotFound('Page not found');
        }

        // Check if user has access to the page
        $this->userContextAwareService->checkAdminAccess((string) $page->getKeyword(), 'select');

        $pageType = $page->getPageType();
        if (!$pageType) {
            throw ServiceException::withText(
                'page_type_missing',
                sprintf("Page %s does not have a page type assigned", $page->getKeyword()),
                \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST
            );
        }

        // Get page type fields based on the page's type
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('ptf', 'f', 'ft')
            ->from(PageTypeField::class, 'ptf')
            ->innerJoin('ptf.field', 'f')
            ->innerJoin('f.type', 'ft')
            ->where('ptf.pageType = :pageTypeId')
            ->setParameter('pageTypeId', $pageType->getId())
            ->orderBy('f.id', 'ASC');

        /** @var list<PageTypeField> $pageTypeFields */
        $pageTypeFields = $qb->getQuery()->getResult();

        // Get page fields associated with this page
        $pageFieldsMap = [];
        $pageFields = $this->entityManager->getRepository(PageTypeField::class)->findBy(['pageType' => $pageType->getId()]);
        foreach ($pageFields as $pageField) {
            $mapFieldId = $pageField->getField()?->getId();
            if ($mapFieldId !== null) {
                $pageFieldsMap[$mapFieldId] = $pageField;
            }
        }

        // What the page stores: its texts (field name => language id => content) and its properties (field name => content)
        $pageId = (int) $page->getId();
        $texts = $this->texts->all(TextStore::OWNER_PAGE, [$pageId])[$pageId] ?? [];
        $properties = $this->properties->ofPages([$pageId])[$pageId] ?? [];
        $localeOf = [];
        /** @var list<Language> $liveLanguages */
        $liveLanguages = $this->entityManager->getRepository(Language::class)->findLiveLanguages();
        foreach ($liveLanguages as $language) {
            $localeOf[(int) $language->getId()] = (string) $language->getLocale();
        }

        // Format fields with their texts or their value
        $formattedFields = [];
        foreach ($pageTypeFields as $pageTypeField) {
            $field = $pageTypeField->getField();
            if (!$field) {
                continue;
            }
            $fieldId = (int) $field->getId();

            // Get the pageField if it exists for this field
            $pageField = $pageFieldsMap[$fieldId] ?? null;

            $fieldData = [
                'id' => $fieldId,
                'name' => $field->getName(),
                'title' => $pageField ? $pageField->getTitle() : null,
                'type' => $field->getType() ? $field->getType()->getName() : null,
                'default_value' => $pageField ? $pageField->getDefaultValue() : null,
                'help' => $pageField ? $pageField->getHelp() : null,
                'config' => $field->getConfig(),
                'translatable' => $field->isTranslatable(),  // a text (per language) or a property (stored once)
                'translations' => [],
            ];

            $name = (string) $field->getName();
            if ($field->isTranslatable()) {
                foreach ($texts[$name] ?? [] as $languageId => $content) {
                    $fieldData['translations'][] = [
                        'language_id' => $languageId,
                        'language_code' => $localeOf[$languageId] ?? '',
                        'content' => $content,
                    ];
                }
            } else {
                $fieldData['value'] = $properties[$name] ?? null;
            }

            $formattedFields[] = $fieldData;
        }

        // `pages.id_page_access_types` is NOT NULL: every page has a type.
        $pageAccessType = $page->getPageAccessType()
            ?? throw new \LogicException(sprintf('Page "%s" has no access type.', (string) $page->getKeyword()));
        $pageSurface = $page->getPageSurface();

        // Return page data with fields and their translations
        return [
            'page' => [
                "id" => $page->getId(),
                "keyword" => $page->getKeyword(),
                "url" => $page->getUrl(),
                "parentPage" => null,
                "pageType" => [
                    "id" => $pageType->getId(),
                    "name" => $pageType->getName()
                ],
                "idType" => $page->getIdType(),
                "pageAccessType" => [
                    "id" => $pageAccessType->getId(),
                    "typeCode" => "pageAccessTypes",
                    "lookupCode" => $pageAccessType->getLookupCode(),
                    "lookupValue" => $pageAccessType->getLookupValue(),
                    "lookupDescription" => $pageAccessType->getLookupDescription()
                ],
                // CMS-in-CMS surface axis (issue #30). NULL FK resolves to
                // `public`; `pageSurface` carries the full lookup for editors.
                "pageSurface" => $pageSurface ? [
                    "id" => $pageSurface->getId(),
                    "typeCode" => "pageSurface",
                    "lookupCode" => $pageSurface->getLookupCode(),
                    "lookupValue" => $pageSurface->getLookupValue(),
                    "lookupDescription" => $pageSurface->getLookupDescription()
                ] : null,
                "surface" => $page->getPageSurfaceCode(),
                "headless" => $page->isHeadless(),
                "openAccess" => $page->isOpenAccess(),
                "system" => $page->isSystem(),
                "navigationMembership" => $this->navigationAssignmentService->getMembershipBadgesForPage((int) $page->getId()),
            ],
            'fields' => $formattedFields,
            // CMS-editable public route contract for the locked Routes panel
            // (issue #30). Round-trips with updatePage's `pageData.routes` sync.
            'routes' => $this->pageRouteService->getRoutesForPage((int) $page->getId())
        ];
    }

    /**
     * Update page field translations
     * 
     * @param Page $page The page entity
     * @param list<array<string, mixed>> $fields The fields to update
     * @throws ServiceException If validation fails
     */
    public function updatePageFields(Page $page, array $fields): void
    {
        if (empty($fields)) {
            return;
        }

        // Validate that all fields belong to the page's page type
        $fieldIds = array_map(fn ($v): int => $this->asInt($v), array_column($fields, 'fieldId'));
        $pageType = $page->getPageType();
        if (!$pageType) {
            throw ServiceException::withText(
                'page_type_missing',
                sprintf("Page %s does not have a page type assigned", $page->getKeyword()),
                Response::HTTP_BAD_REQUEST
            );
        }

        $this->validatePageTypeFields($fieldIds, (int) $pageType->getId(), $this->entityManager);
        $this->assertCmsDefaultLanguageExists($page, $fields);

        foreach ($fields as $fieldData) {
            $field = $this->entityManager->getRepository(Field::class)->find($this->asInt($fieldData['fieldId'] ?? null));
            if (!$field instanceof Field) {
                continue; // validatePageTypeFields has refused an unknown field
            }
            $content = $this->asString($fieldData['content'] ?? null);
            if (!$field->isTranslatable()) {
                $this->fieldValues->writePageField((int) $page->getId(), $field, null, $content);
                continue;
            }
            $languageId = $this->asInt($fieldData['languageId'] ?? null);
            if ($this->entityManager->getRepository(Language::class)->findLive($languageId) === null) {
                throw new ServiceException('language_unknown', Response::HTTP_BAD_REQUEST, ['code' => 'language_unknown', 'language_id' => $languageId]);
            }
            $this->fieldValues->writePageField((int) $page->getId(), $field, $languageId, $content);
        }
        // Invalidate page cache after updates
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $page->getId());
        $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->invalidateAllListsInCategory();
        $this->navigationCacheInvalidator->invalidateForPage((int) $page->getId());
    }

    /**
     * The CMS default language must be a language of the install: a value that is no language would leave every
     * reader of a text without a language to ask for.
     *
     * @param list<array<string, mixed>> $fields
     * @throws ServiceException 400 when the value is no language
     */
    private function assertCmsDefaultLanguageExists(Page $page, array $fields): void
    {
        if ($page->getKeyword() !== CmsPreferenceService::TPFWB_CMS_PREFERENCES_KEYWORD) {
            return;
        }

        foreach ($fields as $fieldData) {
            $field = $this->entityManager->getRepository(Field::class)->find($this->asInt($fieldData['fieldId'] ?? null));
            if (!$field instanceof Field || $field->getName() !== 'default_language_id') {
                continue;
            }
            $content = trim($this->asString($fieldData['content'] ?? ''));
            if ($content !== '' && $this->entityManager->getRepository(Language::class)->findLive((int) $content) === null) {
                // Same code as other unknown/marked language refusals (P2); message names the CMS default field.
                throw ServiceException::withText(
                    'language_unknown',
                    'The CMS default language must be a live language of the install',
                    Response::HTTP_BAD_REQUEST,
                    ['code' => 'language_unknown', 'language_id' => (int) $content],
                );
            }
        }
    }
}
