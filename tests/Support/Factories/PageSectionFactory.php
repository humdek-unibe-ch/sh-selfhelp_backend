<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Support\Factories;

use App\Entity\Field;
use App\Entity\Group;
use App\Entity\Lookup;
use App\Entity\PageProperty;
use App\Entity\Page;
use App\Entity\PagesSection;
use App\Entity\PageType;
use App\Entity\Section;
use App\Entity\SectionProperty;
use App\Entity\SectionsHierarchy;
use App\Entity\Style;
use App\Entity\Text;
use App\Service\ACL\ACLService;
use App\Service\Cache\Core\CacheService;
use App\Service\Core\LookupService;
use App\Service\Text\FieldValueStore;
use App\Service\Text\PropertyStore;
use App\Service\Text\StructureTexts;
use App\Service\Text\TextStore;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Builds `qa_`-prefixed pages, form sections, their `rel_pages_sections` link,
 * and (optionally) group ACL grants — the graph the frontend
 * {@see \App\Controller\Api\V1\Frontend\FormController} and
 * {@see \App\Service\CMS\FormValidationService} validate against.
 *
 * Sections are created exactly like production
 * ({@see \App\Service\CMS\Admin\SectionCreationService}: new Section + setName +
 * setStyle), using the seeded `form-record` / `form-log` styles. Pages reuse a
 * seeded {@see PageType} and the `web` page-access lookup. Everything is created
 * through the real EntityManager inside the DAMA transaction and rolled back at
 * tearDown; the keyword is deterministic (anti-flakiness) and qa-prefixed.
 */
final class PageSectionFactory
{
    private ?FieldValueStore $fieldValues = null;
    private ?StructureTexts $structures = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ACLService $aclService,
        private readonly LookupService $lookupService,
        private readonly CacheService $cache,
    ) {
    }

    /**
     * Create a page with one linked form section.
     *
     * @return array{0: Page, 1: Section}
     */
    public function createFormPage(
        string $keyword,
        bool $openAccess,
        string $styleName = 'form-record',
    ): array {
        $page = $this->createPage($keyword, $openAccess);
        $section = $this->createSection($keyword . '_form', $styleName);
        $this->linkSectionToPage($page, $section, 10);

        return [$page, $section];
    }

    public function createPage(string $keyword, bool $openAccess): Page
    {
        $existing = $this->em->getRepository(Page::class)->findOneBy(['keyword' => $keyword]);
        if ($existing instanceof Page) {
            return $existing;
        }

        $page = new Page();
        $page->setKeyword($keyword);
        $page->setUrl('/' . str_replace('_', '-', $keyword));
        $page->setPageType($this->anyPageType());
        $page->setPageAccessType($this->webAccessType());
        $page->setIsHeadless(false);
        $page->setIsOpenAccess($openAccess);
        $this->em->persist($page);
        $this->em->flush();

        // DAMA reuses auto-increment IDs across tests while Redis persists, so a
        // previous run's cached page-by-keyword resolution, section hierarchy, or
        // ACL for the same id/keyword would otherwise leak in. Bump the relevant
        // category generations so every page-derived lookup recomputes from the
        // DB (which holds this test's fresh rows inside the DAMA transaction).
        $this->invalidatePageScopedCaches();

        return $page;
    }

    public function createSection(string $name, string $styleName = 'form-record'): Section
    {
        $section = new Section();
        $section->setName($name);
        $section->setStyle($this->style($styleName));
        $this->em->persist($section);
        $this->em->flush();

        return $section;
    }

    public function linkSectionToPage(Page $page, Section $section, int $position = 10): PagesSection
    {
        $link = new PagesSection();
        $link->setPage($page);
        $link->setSection($section);
        $link->setPosition($position);
        $this->em->persist($link);
        $this->em->flush();

        // The section-belongs-to-page check reads a cached hierarchy keyed by the
        // (reused) page id; refresh it so the new link is observed.
        $this->invalidatePageScopedCaches();

        return $link;
    }

    /**
     * Put a section inside another one (`rel_sections_hierarchy`), like a form
     * inside a list.
     */
    public function linkSectionToParent(Section $parent, Section $child, int $position = 10): SectionsHierarchy
    {
        $link = new SectionsHierarchy();
        $link->setParentSection($parent);
        $link->setChildSection($child);
        $link->setPosition($position);
        $this->em->persist($link);
        $this->em->flush();

        $this->invalidatePageScopedCaches();

        return $link;
    }

    /**
     * Store the value of a field of a section through the real stores ({@see FieldValueStore}), so a fixture and a save
     * agree where a value goes: a translatable field is a text in `$languageId` (default: the lowest language id), any
     * other field is one property (the language is ignored). A value set before is overwritten.
     *
     * A structured property (the options of a select, the columns of a list) may be given with the texts of its items
     * inside the JSON, the way a fixture is easiest to read: the texts are cut out and stored in `$languageId`, the rest
     * is the property. The store itself refuses such a value (`text_in_structure`); the stores are tested for that.
     */
    public function setSectionField(Section $section, string $fieldName, string $content, ?int $languageId = null): void
    {
        $field = $this->field($fieldName);
        $sectionId = (int) $section->getId();
        $language = $languageId ?? $this->lowestLanguageId();
        if ($field->isTranslatable()) {
            $this->fieldValues()->writeSectionField($sectionId, $field, $language, $content);
        } else {
            [$property, $itemTexts] = $this->withoutInlineTexts($fieldName, $content);
            $this->fieldValues()->writeSectionField($sectionId, $field, null, $property);
            foreach ($itemTexts as [$itemId, $part, $text]) {
                $this->fieldValues()->writeSectionItemText($sectionId, $fieldName, $itemId, $part, $language, $text);
            }
        }

        $this->invalidatePageScopedCaches();
    }

    /**
     * A structured property without the texts of its items, and those texts.
     *
     * @return array{0: string, 1: list<array{0: string, 1: string|null, 2: string}>} the property, and the texts as
     *         [item id, text member (null = the first), text]
     */
    private function withoutInlineTexts(string $fieldName, string $content): array
    {
        $declared = $this->structures()->declarations()[$fieldName] ?? [];
        $decoded = $declared === [] ? null : json_decode($content, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            return [$content, []];
        }

        $texts = [];
        foreach ($declared as $declaration) {
            if ($declaration['items'] !== '[*]') {
                continue;
            }
            foreach ($decoded as &$item) {
                $rawId = is_array($item) ? ($item[$declaration['id']] ?? null) : null;
                if (!is_array($item) || !is_scalar($rawId) || is_bool($rawId) || (string) $rawId === '') {
                    continue;
                }
                foreach ($declaration['texts'] as $position => $member) {
                    if (isset($item[$member]) && is_string($item[$member])) {
                        $texts[] = [(string) $rawId, $position === 0 ? null : $member, $item[$member]];
                        unset($item[$member]);
                    }
                }
            }
            unset($item);
        }

        return [
            $texts === [] ? $content : json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $texts,
        ];
    }

    /**
     * Store the value of a field of a page: a text in `$languageId` (default: the lowest language id) when the field is
     * translatable, else one property.
     */
    public function setPageField(Page $page, string $fieldName, string $content, ?int $languageId = null): void
    {
        $field = $this->field($fieldName);
        $this->fieldValues()->writePageField(
            (int) $page->getId(),
            $field,
            $field->isTranslatable() ? ($languageId ?? $this->lowestLanguageId()) : null,
            $content,
        );

        $this->invalidatePageScopedCaches();
    }

    /** The lowest language id: German on the seeded installation. */
    public function lowestLanguageId(): int
    {
        $lowest = $this->em->getConnection()->fetchOne('SELECT MIN(id) FROM languages');
        if (!is_numeric($lowest)) {
            throw new \LogicException('No language is seeded.');
        }

        return (int) $lowest;
    }

    /**
     * Grant a group full or partial ACL on a page and drop the cached ACL so the
     * grant is observed on the next check.
     *
     * The test cache is Redis-backed and persists across tests/runs, while DAMA
     * only rolls back the DB and reuses auto-increment page IDs — so a previous
     * test's cached ACL for the same page id would otherwise leak in.
     * {@see ACLService::hasAccess} caches three layers (an entity-scoped outer
     * item, a category-only inner item, and the {@see \App\Repository\AclRepository}
     * list), so the only reliable clear is bumping the permissions category
     * generation, which is part of every key.
     *
     * @param list<int> $affectedUserIds accepted for readability; the category
     *                                   bump already covers every user
     */
    public function grantGroupAcl(
        Page $page,
        Group $group,
        array $affectedUserIds = [],
        bool $select = true,
    ): void {
        $this->aclService->addGroupAcl($page, $group, $this->em, $select);
        $this->em->flush();

        $this->invalidatePageScopedCaches();
    }

    /**
     * Bump the page/section/permissions category generations so every cached
     * page-by-keyword lookup, section hierarchy, and ACL layer recomputes from
     * the DB (see {@see createPage}).
     */
    public function invalidatePageScopedCaches(): void
    {
        foreach ([
            CacheService::CATEGORY_PAGES,
            CacheService::CATEGORY_SECTIONS,
            CacheService::CATEGORY_PERMISSIONS,
        ] as $category) {
            $this->cache->withCategory($category)->invalidateCategory();
        }
    }

    private function anyPageType(): PageType
    {
        $pageType = $this->em->getRepository(PageType::class)->findOneBy(['name' => PageType::CONTENT]);
        if (!$pageType instanceof PageType) {
            throw new \RuntimeException('Missing page type "' . PageType::CONTENT . '". Run: composer test:reset-db');
        }

        return $pageType;
    }

    private function webAccessType(): Lookup
    {
        $lookup = $this->lookupService->findByTypeAndCode(LookupService::PAGE_ACCESS_TYPES, 'web');
        if (!$lookup instanceof Lookup) {
            throw new \RuntimeException('Missing pageAccessTypes/web lookup. Run: composer test:reset-db');
        }

        return $lookup;
    }

    private function style(string $name): Style
    {
        $style = $this->em->getRepository(Style::class)->findOneBy(['name' => $name]);
        if (!$style instanceof Style) {
            throw new \RuntimeException(sprintf('Missing seeded style "%s". Run: composer test:reset-db', $name));
        }

        return $style;
    }

    private function field(string $name): Field
    {
        $field = $this->em->getRepository(Field::class)->findOneBy(['name' => $name]);
        if (!$field instanceof Field) {
            throw new \RuntimeException(sprintf('Missing field "%s". Run: composer test:reset-db', $name));
        }

        return $field;
    }

    private function fieldValues(): FieldValueStore
    {
        if ($this->fieldValues !== null) {
            return $this->fieldValues;
        }
        $texts = $this->em->getRepository(Text::class);
        $sectionProperties = $this->em->getRepository(SectionProperty::class);
        $pageProperties = $this->em->getRepository(PageProperty::class);

        return $this->fieldValues = new FieldValueStore(
            new TextStore($texts, new \Symfony\Component\Clock\NativeClock()),
            new PropertyStore($sectionProperties, $pageProperties),
            $this->structures(),
        );
    }

    private function structures(): StructureTexts
    {
        if ($this->structures !== null) {
            return $this->structures;
        }
        return $this->structures = new StructureTexts($this->em->getRepository(Field::class));
    }
}
