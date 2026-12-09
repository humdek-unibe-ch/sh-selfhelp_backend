<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\Page;
use App\Repository\LanguageRepository;
use App\Repository\PageRepository;
use App\Service\Cache\Core\CacheService;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Core\BaseService;
use App\Util\TranslationContentHelper;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Centralized service for managing global variables from sh-global-values page
 *
 * This service consolidates all global variable operations to eliminate duplication
 * between DataVariableResolver and VariableResolverService.
 */
class GlobalVariableService extends BaseService implements ResetInterface
{
    private const SH_GLOBAL_VALUES_KEYWORD = 'sh-global-values';
    private const PF_GLOBAL_VALUES = 'global_values';

    // Request-scoped memoization. Symfony shared services live for a single HTTP request,
    // so these properties act as a zero-overhead in-request cache. Without them the
    // page lookup below ran 200+ times on pages that interpolate many sections, each
    // hitting MySQL round-trip latency. See SectionTreeProcessor::processSectionsRecursively.
    // A long-lived worker (and a test that changes the default language) forgets them
    // through {@see self::reset()}.
    private ?Page $memoizedGlobalPage = null;
    private bool $globalPageLoaded = false;
    /** @var array<int, array<array-key, mixed>> keyed by languageId */
    private array $memoizedGlobalValuesByLanguage = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /**
     * Get global variable VALUES for a specific language
     *
     * One value per variable name: the requested language's value when it is not missing, else the
     * effective default language's value (the translation chain, per variable). A variable that is
     * missing everywhere along the chain is still listed, with its (empty) stored value.
     *
     * @param int $languageId Language ID to get values for
     * @return array<array-key, mixed> Array of variable names to their values (e.g., ['my_var' => 'english'])
     */
    public function getGlobalVariableValues(int $languageId): array
    {
        if (array_key_exists($languageId, $this->memoizedGlobalValuesByLanguage)) {
            return $this->memoizedGlobalValuesByLanguage[$languageId];
        }

        $globalPage = $this->getGlobalPage();

        if (!$globalPage) {
            return $this->memoizedGlobalValuesByLanguage[$languageId] = [];
        }

        // The chain ends in the effective default language, so it is part of the key: a change of
        // the default is a new entry, never a stale one.
        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = TranslationResolver::chainFor($languageId, $defaultLanguageId);
        $cacheKey = "global_variable_values_{$languageId}_d{$defaultLanguageId}";

        $values = $this->cache
            ->withCategory(CacheService::CATEGORY_PAGES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $globalPage->getId())
            ->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, $languageId)
            ->getItem($cacheKey, function () use ($globalPage, $chain) {
                /** @var array<array-key, mixed> $values */
                $values = [];
                /** @var array<array-key, true> $resolved variables that already hold a value that is not missing */
                $resolved = [];
                // One query for every language of the chain, read in chain order below.
                $storedByLanguage = $this->getPageFieldValuesByLanguages($globalPage, self::PF_GLOBAL_VALUES, $chain);
                foreach ($chain as $chainLanguageId) {
                    $globalValuesJson = $storedByLanguage[$chainLanguageId] ?? null;
                    $globalValues = $globalValuesJson ? json_decode($globalValuesJson, true) : null;
                    if (!is_array($globalValues)) {
                        continue;
                    }
                    foreach ($globalValues as $name => $value) {
                        if (isset($resolved[$name])) {
                            continue;
                        }
                        if (!TranslationContentHelper::isEffectivelyEmpty($value)) {
                            $values[$name] = $value;
                            $resolved[$name] = true;
                        } elseif (!array_key_exists($name, $values)) {
                            // Keep the variable listed (empty) when no language of the chain fills it.
                            $values[$name] = $value;
                        }
                    }
                }

                return $values;
            });

        return $this->memoizedGlobalValuesByLanguage[$languageId] = $values;
    }

    /**
     * Forget what this request has already read: a long-lived worker, or a test
     * that changes the global values or the default language between two reads.
     */
    public function reset(): void
    {
        $this->memoizedGlobalPage = null;
        $this->globalPageLoaded = false;
        $this->memoizedGlobalValuesByLanguage = [];
    }

    /**
     * Get global variable NAMES across all languages as a `token => label` map.
     *
     * Returns unique variable tokens that exist in any language, prefixed with
     * 'globals.'. The token doubles as its own label (global values carry no
     * separate display name). Used for the CMS variable picker.
     *
     * @return array<string, string> token => label (e.g., ['globals.my_var' => 'globals.my_var'])
     */
    public function getGlobalVariableNames(): array
    {
        $cacheKey = "global_variable_names_all_languages";
        $globalPage = $this->getGlobalPage();

        // Build cache service with dependencies on global page and all languages
        $cacheService = $this->cache->withCategory(CacheService::CATEGORY_PAGES);

        if ($globalPage) {
            $cacheService = $cacheService->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, (int) $globalPage->getId());
        }

        // Add all languages as dependencies
        $allLanguages = $this->languageRepository->findAllLanguages();
        foreach ($allLanguages as $language) {
            $cacheService = $cacheService->withEntityScope(CacheService::ENTITY_SCOPE_LANGUAGE, (int) $language->getId());
        }

        return $cacheService->getList($cacheKey, function () use ($globalPage, $allLanguages) {
            $variables = [];

            if (!$globalPage) {
                return $variables;
            }

            // Get global variables for each language
            foreach ($allLanguages as $language) {
                $globalValuesJson = $this->getPageFieldValueByLanguage($globalPage, self::PF_GLOBAL_VALUES, (int) $language->getId());
                if ($globalValuesJson) {
                    $globalValues = json_decode($globalValuesJson, true);
                    if (is_array($globalValues)) {
                        foreach (array_keys($globalValues) as $key) {
                            $token = 'globals.' . $key;
                            // Token doubles as its own label; map keys dedupe.
                            $variables[$token] = $token;
                        }
                    }
                }
            }

            return $variables;
        });
    }

    /**
     * Get the global values page
     *
     * Result is memoized for the lifetime of the request — the same Page entity is
     * requested many times per page render (once per interpolated section), and
     * each findOneBy was issuing a fresh SQL round-trip.
     *
     * @return Page|null The global values page or null if not found
     */
    private function getGlobalPage(): ?Page
    {
        if ($this->globalPageLoaded) {
            return $this->memoizedGlobalPage;
        }

        try {
            $this->memoizedGlobalPage = $this->pageRepository->findOneBy(['keyword' => self::SH_GLOBAL_VALUES_KEYWORD]);
        } catch (\Exception $e) {
            $this->memoizedGlobalPage = null;
        }

        $this->globalPageLoaded = true;
        return $this->memoizedGlobalPage;
    }

    /**
     * The content of one page field in several languages, read with one query.
     *
     * @param list<int> $languageIds
     * @return array<int, string> language id => stored content; a language with no stored content is absent
     */
    private function getPageFieldValuesByLanguages(Page $page, string $fieldName, array $languageIds): array
    {
        if ($languageIds === []) {
            return [];
        }

        try {
            $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT pft.id_languages, pft.content
                 FROM pages_fields_translation pft
                 INNER JOIN fields f ON pft.id_fields = f.id
                 WHERE pft.id_pages = :pageId
                   AND f.name = :fieldName
                   AND pft.id_languages IN (:languageIds)',
                ['pageId' => $page->getId(), 'fieldName' => $fieldName, 'languageIds' => $languageIds],
                ['pageId' => ParameterType::INTEGER, 'fieldName' => ParameterType::STRING, 'languageIds' => ArrayParameterType::INTEGER],
            );
        } catch (\Exception $e) {
            return [];
        }

        $contents = [];
        foreach ($rows as $row) {
            $content = $this->asStringOrNull($row['content'] ?? null);
            if ($content !== null) {
                $contents[$this->asInt($row['id_languages'] ?? 0)] = $content;
            }
        }

        return $contents;
    }

    /**
     * Get page field value by field name and language
     *
     * @param Page $page The page entity
     * @param string $fieldName The field name to look for
     * @param int $languageId The language ID to get the translation for
     * @return string|null The field value or null if not found
     */
    private function getPageFieldValueByLanguage(Page $page, string $fieldName, int $languageId): ?string
    {
        try {
            $conn = $this->entityManager->getConnection();
            $sql = "
                SELECT pft.content
                FROM pages_fields_translation pft
                INNER JOIN fields f ON pft.id_fields = f.id
                WHERE pft.id_pages = :pageId
                AND f.name = :fieldName
                AND pft.id_languages = :languageId
                LIMIT 1
            ";
            $stmt = $conn->prepare($sql);
            $stmt->bindValue('pageId', $page->getId(), \Doctrine\DBAL\ParameterType::INTEGER);
            $stmt->bindValue('fieldName', $fieldName, \Doctrine\DBAL\ParameterType::STRING);
            $stmt->bindValue('languageId', $languageId, \Doctrine\DBAL\ParameterType::INTEGER);
            $result = $stmt->executeQuery();

            $row = $result->fetchAssociative();
            return $row !== false ? $this->asStringOrNull($row['content']) : null;
        } catch (\Exception $e) {
            return null;
        }
    }
}

