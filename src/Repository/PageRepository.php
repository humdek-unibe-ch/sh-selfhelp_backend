<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Repository;

use App\Entity\Page;
use App\Util\DeletedFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Pages are read live by default: a page marked deleted (contract C3) answers "not found" through every finder
 * here, so a visitor's request, a form write, the menus and the search never see it without asking. The admin flows
 * that must see a marked page (the bin, a restore, the history) use the `…IncludingDeleted` finders or
 * {@see list()} with a {@see DeletedFilter}.
 *
 * @extends ServiceEntityRepository<Page>
 */
class PageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Page::class);
    }

    public function find(mixed $id, LockMode|int|null $lockMode = null, int|null $lockVersion = null): ?Page
    {
        $page = parent::find($id, $lockMode, $lockVersion);

        return $page instanceof Page && !$page->isDeleted() ? $page : null;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?Page
    {
        return parent::findOneBy($this->liveCriteria($criteria), $orderBy);
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     * @return list<Page>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
    {
        return array_values(parent::findBy($this->liveCriteria($criteria), $orderBy, $limit, $offset));
    }

    /**
     * @return list<Page>
     */
    public function findAll(): array
    {
        return $this->findBy([]);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria = []): int
    {
        return parent::count($this->liveCriteria($criteria));
    }

    /** The page whether it is live or marked deleted (the bin, a restore, the history). */
    public function findIncludingDeleted(int $id): ?Page
    {
        $page = parent::find($id);

        return $page instanceof Page ? $page : null;
    }

    /** The page with this keyword among the live pages and the marked ones (a restore needs both). */
    public function findOneByKeywordIncludingDeleted(string $keyword, ?DeletedFilter $filter = null): ?Page
    {
        $queryBuilder = $this->createQueryBuilder('p')
            ->andWhere('p.keyword = :keyword')
            ->setParameter('keyword', $keyword)
            ->setMaxResults(1);
        ($filter ?? DeletedFilter::Include)->applyTo($queryBuilder, 'p');

        $page = $queryBuilder->getQuery()->getOneOrNullResult();

        return $page instanceof Page ? $page : null;
    }

    /**
     * The pages of a deletion filter.
     *
     * @return list<Page>
     */
    public function list(DeletedFilter $filter): array
    {
        $queryBuilder = $this->createQueryBuilder('p')->orderBy('p.keyword', 'ASC');
        $filter->applyTo($queryBuilder, 'p');

        /** @var list<Page> $pages */
        $pages = $queryBuilder->getQuery()->getResult();

        return $pages;
    }

    /**
     * Every published page's settings fields, `page id => field name => language id => content`, read from the live
     * copy on the page (`pages.published_json`). A page that is not published, or is marked deleted, has no entry.
     * Never reads the journal (rule 5.6b).
     *
     * @param list<int> $pageIds
     * @return array<int, array<string, array<int, string>>>
     */
    public function fetchPublishedPageFields(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT p.id AS page_id, JSON_EXTRACT(p.published_json, '$.page.fields') AS fields"
            . ' FROM pages p'
            . ' WHERE p.id IN (:ids) AND p.published_json IS NOT NULL AND p.published_version IS NOT NULL AND p.deleted_at IS NULL',
            ['ids' => $pageIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $result = [];
        foreach ($rows as $row) {
            $decoded = is_string($row['fields']) ? json_decode($row['fields'], true) : null;
            if (!is_array($decoded) || !is_numeric($row['page_id'])) {
                continue;
            }
            $fields = [];
            foreach ($decoded as $name => $byLanguage) {
                if (!is_string($name) || !is_array($byLanguage)) {
                    continue;
                }
                foreach ($byLanguage as $languageId => $content) {
                    if (is_scalar($content)) {
                        $fields[$name][(int) $languageId] = (string) $content;
                    }
                }
            }
            $result[(int) $row['page_id']] = $fields;
        }

        return $result;
    }

    /**
     * The properties of every published page, `page id => property name => value`, read from the live copy on the page
     * (`pages.published_json`) like {@see fetchPublishedPageFields()}. A page that is not published, or is marked
     * deleted, has no entry. Never reads the journal (rule 5.6b).
     *
     * @param list<int> $pageIds
     * @return array<int, array<string, string>>
     */
    public function fetchPublishedPageProperties(array $pageIds): array
    {
        if ($pageIds === []) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT p.id AS page_id, JSON_EXTRACT(p.published_json, '$.page.properties') AS properties"
            . ' FROM pages p'
            . ' WHERE p.id IN (:ids) AND p.published_json IS NOT NULL AND p.published_version IS NOT NULL AND p.deleted_at IS NULL',
            ['ids' => $pageIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $result = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['page_id'])) {
                continue;
            }
            $decoded = is_string($row['properties']) ? json_decode($row['properties'], true) : null;
            $properties = [];
            foreach (is_array($decoded) ? $decoded : [] as $name => $content) {
                if (is_string($name) && is_scalar($content)) {
                    $properties[$name] = (string) $content;
                }
            }
            $result[(int) $row['page_id']] = $properties;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $criteria
     * @return array<string, mixed>
     */
    private function liveCriteria(array $criteria): array
    {
        if (!array_key_exists('deletedAt', $criteria)) {
            $criteria['deletedAt'] = null;
        }

        return $criteria;
    }
}
