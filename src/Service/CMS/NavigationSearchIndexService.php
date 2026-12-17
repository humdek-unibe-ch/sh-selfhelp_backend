<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Entity\Page;
use App\Entity\PageSearchIndex;
use App\Repository\LanguageRepository;
use App\Repository\LookupCodeSql;
use App\Repository\PageRepository;
use App\Repository\PageSearchIndexRepository;
use App\Service\Core\BaseService;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Maintains the searchable text projection used by {@see NavigationSearchService}.
 */
class NavigationSearchIndexService extends BaseService
{
    /** Search field policy limiting matches to indexed title + description. */
    public const FIELD_POLICY_PAGE_METADATA_ONLY = 'page_metadata_only';

    /** Field names excluded from body indexing (submissions, secrets, raw config). */
    private const EXCLUDED_FIELD_NAMES = [
        'data_config',
        'json_config',
        'css',
        'css_mobile',
        'own_entries_only',
        'data_table',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PageRepository $pageRepository,
        private readonly PageSearchIndexRepository $pageSearchIndexRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    public function rebuildForPage(int $pageId): void
    {
        if (!$this->searchIndexTableExists()) {
            return;
        }

        $page = $this->pageRepository->find($pageId);
        if (!$page instanceof Page) {
            return;
        }

        $languages = $this->languageRepository->findLiveLanguages();
        foreach ($languages as $language) {
            $languageId = (int) $language->getId();
            $projection = $this->buildProjectionForPage($pageId, $languageId);
            if ($projection === null) {
                $existing = $this->pageSearchIndexRepository->findOneByPageAndLanguage($pageId, $languageId);
                if ($existing instanceof PageSearchIndex) {
                    $this->entityManager->remove($existing);
                }
                continue;
            }

            $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone(new \DateTimeZone('UTC'));
            $row = $this->pageSearchIndexRepository->findOneByPageAndLanguage($pageId, $languageId)
                ?? (new PageSearchIndex($now))->setPage($page)->setLanguage($language);
            $row->setTitleText($projection['title'], $now);
            $row->setDescriptionText($projection['description'], $now);
            $row->setBodyText($projection['body'], $now);
            $this->entityManager->persist($row);
        }

        $this->entityManager->flush();
    }

    public function deleteForPage(int $pageId): void
    {
        if (!$this->searchIndexTableExists()) {
            return;
        }

        $this->pageSearchIndexRepository->deleteForPage($pageId);
    }

    /**
     * @param array<int, true> $accessiblePageIds
     *
     * @return list<array{page_id: int, keyword: string, url: string|null, weight: int, snippet_source: string, snippet_text: string}>
     */
    public function searchIndexedContent(
        int $languageId,
        string $query,
        int $limit,
        array $accessiblePageIds,
        string $fieldPolicy = 'all_display_text',
    ): array {
        if ($accessiblePageIds === [] || !$this->searchIndexTableExists()) {
            return [];
        }

        $needle = mb_strtolower($query);
        $like = '%' . addcslashes($needle, '%_') . '%';
        $pageIdList = array_keys($accessiblePageIds);

        // `page_metadata_only` restricts matching to title + description;
        // `all_display_text` also matches the indexed body text.
        $matchBody = $fieldPolicy !== self::FIELD_POLICY_PAGE_METADATA_ONLY;
        $bodyClause = $matchBody ? "OR LOWER(COALESCE(psi.body_text, '')) LIKE ?" : '';

        $connection = $this->entityManager->getConnection();
        $placeholders = implode(',', array_fill(0, count($pageIdList), '?'));
        // Cross-language search: match content indexed in ANY language, but
        // order current-language rows first so their snippet wins the
        // per-page dedupe below (searching "Impressum" from the English UI
        // must still surface the page).
        $sql = <<<SQL
            SELECT p.id AS page_id, p.keyword, p.url,
                   psi.title_text, psi.description_text, psi.body_text
            FROM page_search_index psi
            INNER JOIN pages p ON p.id = psi.id_pages
            WHERE p.id IN ({$placeholders})
              AND p.deleted_at IS NULL
              AND (
                LOWER(COALESCE(psi.title_text, '')) LIKE ?
                OR LOWER(COALESCE(psi.description_text, '')) LIKE ?
                {$bodyClause}
              )
            ORDER BY (psi.id_languages = ?) DESC
            LIMIT ?
            SQL;

        $likeParams = $matchBody ? [$like, $like, $like] : [$like, $like];
        $likeTypes = array_fill(0, count($likeParams), ParameterType::STRING);

        $params = array_merge($pageIdList, $likeParams, [$languageId, $limit * 4]);
        $types = array_merge(
            array_fill(0, count($pageIdList), ParameterType::INTEGER),
            $likeTypes,
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->executeQuery($sql, $params, $types)->fetchAllAssociative();

        $hits = [];
        $seenPages = [];
        foreach ($rows as $row) {
            $pageIdRaw = $row['page_id'] ?? null;
            if (!is_numeric($pageIdRaw)) {
                continue;
            }
            $pageId = (int) $pageIdRaw;
            if (isset($seenPages[$pageId])) {
                continue;
            }
            $keywordRaw = $row['keyword'] ?? '';
            $keyword = is_string($keywordRaw) ? $keywordRaw : '';
            $title = is_string($row['title_text'] ?? null) ? $row['title_text'] : '';
            $description = is_string($row['description_text'] ?? null) ? $row['description_text'] : '';
            $body = is_string($row['body_text'] ?? null) ? $row['body_text'] : '';

            $weight = 0;
            $snippetSource = 'content';
            $snippetText = '';
            if ($title !== '' && str_contains(mb_strtolower($title), $needle)) {
                $weight = 30;
                $snippetSource = 'title';
                $snippetText = $title;
            } elseif ($description !== '' && str_contains(mb_strtolower($description), $needle)) {
                $weight = 20;
                $snippetSource = 'description';
                $snippetText = $description;
            } elseif ($matchBody && $body !== '' && str_contains(mb_strtolower($body), $needle)) {
                $weight = 10;
                $snippetSource = 'content';
                $snippetText = $this->extractSnippet($body, $query);
            }

            if ($weight === 0) {
                continue;
            }

            $hits[] = [
                'page_id' => $pageId,
                'keyword' => $keyword,
                'url' => is_string($row['url'] ?? null) ? $row['url'] : null,
                'weight' => $weight,
                'snippet_source' => $snippetSource,
                'snippet_text' => $snippetText,
            ];
            $seenPages[$pageId] = true;
        }

        usort($hits, static fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);

        return array_slice($hits, 0, $limit);
    }

    /**
     * @return array{title: string|null, description: string|null, body: string|null}|null
     */
    private function buildProjectionForPage(int $pageId, int $languageId): ?array
    {
        $connection = $this->entityManager->getConnection();

        $pageKind = LookupCodeSql::textOwnerKindId("'page'");
        $sectionKind = LookupCodeSql::textOwnerKindId("'section'");

        $titleSql = <<<SQL
            SELECT t.content
            FROM texts t
            WHERE t.id_text_owner_kinds = {$pageKind}
              AND t.owner_id = :pageId
              AND t.id_languages = :langId
              AND t.text_key IN ('title', 'name')
            ORDER BY FIELD(t.text_key, 'title', 'name')
            LIMIT 1
            SQL;
        $title = $connection->fetchOne($titleSql, ['pageId' => $pageId, 'langId' => $languageId]);

        $descriptionSql = <<<SQL
            SELECT t.content
            FROM texts t
            WHERE t.id_text_owner_kinds = {$pageKind}
              AND t.owner_id = :pageId
              AND t.id_languages = :langId
              AND t.text_key IN ('description', 'meta_description')
            LIMIT 1
            SQL;
        $description = $connection->fetchOne($descriptionSql, ['pageId' => $pageId, 'langId' => $languageId]);

        $excluded = implode(',', array_map(
            static fn (string $name): string => $connection->quote($name),
            self::EXCLUDED_FIELD_NAMES,
        ));

        $bodySql = <<<SQL
            SELECT t.content
            FROM texts t
            INNER JOIN rel_pages_sections ps ON ps.id_sections = t.owner_id
            WHERE t.id_text_owner_kinds = {$sectionKind}
              AND ps.id_pages = :pageId
              AND t.id_languages = :langId
              AND t.text_key NOT IN ({$excluded})
              AND t.content IS NOT NULL
              AND TRIM(t.content) <> ''
            SQL;
        /** @var list<scalar|null> $bodyRows */
        $bodyRows = $connection->fetchFirstColumn($bodySql, ['pageId' => $pageId, 'langId' => $languageId]);

        $bodyParts = [];
        foreach ($bodyRows as $content) {
            if (!is_string($content)) {
                continue;
            }
            $plain = trim(strip_tags($content));
            if ($plain !== '') {
                $bodyParts[] = $plain;
            }
        }
        $body = $bodyParts === [] ? null : implode("\n", $bodyParts);

        $titleStr = is_string($title) ? trim(strip_tags($title)) : null;
        $descriptionStr = is_string($description) ? trim(strip_tags($description)) : null;

        if (($titleStr === null || $titleStr === '') && ($descriptionStr === null || $descriptionStr === '') && $body === null) {
            return null;
        }

        return [
            'title' => $titleStr !== '' ? $titleStr : null,
            'description' => $descriptionStr !== '' ? $descriptionStr : null,
            'body' => $body,
        ];
    }

    private function extractSnippet(string $text, string $query): string
    {
        $plain = trim($text);
        $pos = mb_stripos($plain, $query);
        if ($pos === false) {
            return mb_substr($plain, 0, 120);
        }
        $start = max(0, $pos - 40);

        return mb_substr($plain, $start, 120);
    }

    private function searchIndexTableExists(): bool
    {
        return $this->entityManager->getConnection()->createSchemaManager()->tablesExist(['page_search_index']);
    }
}
