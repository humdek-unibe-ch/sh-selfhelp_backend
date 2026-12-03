<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\System;

use App\Repository\PageRepository;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\BaseService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Reads the nine mobile app update texts from `sh-mobile-config` in the request
 * language through {@see TranslationResolver}, with page-scoped cache and the
 * English code defaults from {@see MobileAppTextDefaults}.
 */
class MobileAppTextService extends BaseService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly CacheService $cache,
        private readonly TranslationResolver $translationResolver,
    ) {
    }

    /** @return array<string, string> */
    public function getTexts(int $languageId): array
    {
        $fallback = MobileAppTextDefaults::defaults();
        $pageId = $this->pageRepository->findOneBy(['keyword' => MobileAppTextDefaults::PAGE_KEYWORD])?->getId();
        if ($pageId === null) {
            return $fallback;
        }

        $defaultLanguageId = $this->translationResolver->effectiveDefaultLanguageId();
        $chain = $this->translationResolver->chain($languageId);
        if ($chain === []) {
            return $fallback;
        }

        return $this->cache
            ->withCategory(CacheService::CATEGORY_CMS_PREFERENCES)
            ->withEntityScope(CacheService::ENTITY_SCOPE_PAGE, $pageId)
            ->getItem(sprintf('mobile_app_texts_%d_d%d', $languageId, $defaultLanguageId), function () use ($pageId, $chain, $fallback): array {
                $rows = $this->entityManager->getConnection()->fetchAllAssociative(
                    'SELECT f.name, t.id_languages, t.content FROM pages_fields_translation t '
                    . 'JOIN fields f ON f.id = t.id_fields '
                    . 'WHERE t.id_pages = :page AND f.name IN (:fields) AND t.id_languages IN (:languages)',
                    [
                        'page' => $pageId,
                        'fields' => MobileAppTextDefaults::fieldNames(),
                        'languages' => $chain,
                    ],
                    ['fields' => ArrayParameterType::STRING, 'languages' => ArrayParameterType::INTEGER],
                );
                $values = [];
                foreach ($rows as $row) {
                    // The CMS text editor can save inline HTML. The app displays these as plain text.
                    $text = html_entity_decode(strip_tags($this->asString($row['content'])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $values[$this->asString($row['name'])][$this->asInt($row['id_languages'])] = $text;
                }

                $texts = [];
                foreach (MobileAppTextDefaults::FIELD_KEYS as $fieldName => $payloadKey) {
                    $picked = TranslationResolver::pickAlong($values[$fieldName] ?? [], $chain);
                    $texts[$payloadKey] = ($picked !== null && $picked !== '') ? $picked : $fallback[$payloadKey];
                }

                return $texts;
            });
    }
}
