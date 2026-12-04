<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Entity;


use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A page of the CMS. Its keyword is unique among the LIVE pages only (contract C3): `keyword_live` is the keyword of
 * a live page and NULL for a marked one, and the unique key lives on it, so a new page can reuse the keyword of a
 * deleted one and a restore whose keyword is taken again is refused by the database.
 *
 * What visitors are served is the copy on the page itself (`published_json`, the snapshot as the journal kind `page`
 * holds it, and `published_version`, the journal version it copies); the journal is never read to render a page.
 */
#[ORM\Entity(repositoryClass: \App\Repository\PageRepository::class)]
#[ORM\Table(name: 'pages')]
#[ORM\Index(name: 'idx_pages_id_deleted_by_users', columns: ['id_deleted_by_users'])]
#[ORM\Index(name: 'idx_pages_keyword', columns: ['keyword'])]
#[ORM\UniqueConstraint(name: 'uq_pages_keyword_live', columns: ['keyword_live'])]
#[ORM\Index(name: 'idx_pages_id_parent_page', columns: ['id_parent_page'])]
#[ORM\Index(name: 'idx_pages_id_page_types', columns: ['id_page_types'])]
#[ORM\Index(name: 'idx_pages_id_page_access_types', columns: ['id_page_access_types'])]
#[ORM\Index(name: 'idx_pages_id_page_surface', columns: ['id_page_surface'])]
#[ORM\Index(name: 'idx_pages_id_cms_app', columns: ['id_cms_app'])]
class Page
{
    use DeletedMarkerTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'keyword', type: 'string', length: 100)]
    private ?string $keyword = null;

    /**
     * The keyword while the page is live, NULL while it is marked deleted: a database-generated column (never written
     * by the ORM) that carries the unique key, so the keyword is unique among live pages only.
     */
    #[ORM\Column(name: 'keyword_live', type: 'string', length: 100, nullable: true, insertable: false, updatable: false)]
    private ?string $keywordLive = null;

    #[ORM\Column(name: 'url', type: 'string', length: 255, nullable: true)]
    private ?string $url = null;

    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'id_parent_page', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Page $parentPage = null;

    #[ORM\ManyToOne(targetEntity: PageType::class)]
    #[ORM\JoinColumn(name: 'id_page_types', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?PageType $pageType = null;

    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_page_access_types', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?Lookup $pageAccessType = null;

    /**
     * CMS-in-CMS organization axis (issue #30): `public` website pages vs
     * `cms` application pages. NULL is treated as `public`. Independent from
     * `page_type` (field schema + {@see PageKind}).
     */
    #[ORM\ManyToOne(targetEntity: Lookup::class)]
    #[ORM\JoinColumn(name: 'id_page_surface', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Lookup $pageSurface = null;

    #[ORM\Column(name: 'is_headless', type: 'boolean', options: ['default' => 0])]
    private bool $is_headless = false;

    #[ORM\Column(name: 'is_open_access', type: 'boolean', options: ['default' => 0], nullable: true)]
    private ?bool $is_open_access = false;

    /**
     * The live published copy of this page (F362): the snapshot of the published version as JSON text (the page, its
     * sections with every language, its settings, `bound_items`), written in the same transaction as the journal
     * revision it copies. NULL: the page is not published and serves its draft. Rendering, forms, menus and search read
     * this column and never the journal (rule 5.6b).
     */
    #[ORM\Column(name: 'published_json', type: Types::TEXT, length: 4294967295, nullable: true)]
    private ?string $publishedJson = null;

    /** The journal version (kind `page`) that {@see self::$publishedJson} copies; NULL together with it. */
    #[ORM\Column(name: 'published_version', type: Types::INTEGER, nullable: true)]
    private ?int $publishedVersion = null;

    /**
     * Optional CMS app this page belongs to (first-class cms_app product unit).
     * NULL = ordinary content page (not part of a CMS app).
     */
    #[ORM\ManyToOne(targetEntity: CmsApp::class)]
    #[ORM\JoinColumn(name: 'id_cms_app', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?CmsApp $cmsApp = null;

    /**
     * Role of this page inside its CMS app ({@see \App\Service\CMS\Admin\CmsAppRole}).
     * Required when {@see $cmsApp} is set; NULL when unassigned.
     */
    #[ORM\Column(name: 'cms_app_role', type: 'string', length: 32, nullable: true)]
    private ?string $cmsAppRole = null;

    /**
     * Counts the writes of the DRAFT (live-sync C8). Every successful draft write
     * raises it by one, in one conditional UPDATE by
     * {@see \App\Service\CMS\Admin\PageDraftVersionService}; the entity never
     * changes it, so a flush of this entity cannot overwrite a newer value. A
     * client sends the value it holds (`X-Page-Version`), and a write based on an
     * older value is refused with 409.
     */
    #[ORM\Column(name: 'draft_version', type: 'integer', options: ['default' => 1])]
    private int $draftVersion = 1;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKeyword(): ?string
    {
        return $this->keyword;
    }

    public function setKeyword(string $keyword): static
    {
        $this->keyword = $keyword;

        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): static
    {
        $this->url = $url;

        return $this;
    }

    public function getParentPage(): ?Page
    {
        return $this->parentPage;
    }

    public function setParentPage(?Page $parentPage): static
    {
        $this->parentPage = $parentPage;
        return $this;
    }

    public function getPageType(): ?PageType
    {
        return $this->pageType;
    }

    public function setPageType(?PageType $pageType): static
    {
        $this->pageType = $pageType;
        return $this;
    }

    public function getIdType(): ?int
    {
        return $this->pageType?->getId();
    }

    public function setIdType(int $idType): static
    {
        // This is a helper method for backward compatibility
        // In a real application, you'd fetch the PageType entity
        // For now, we'll just store the ID directly if needed
        return $this;
    }

    public function getPageAccessType(): ?Lookup
    {
        return $this->pageAccessType;
    }

    public function setPageAccessType(?Lookup $pageAccessType): static
    {
        $this->pageAccessType = $pageAccessType;
        return $this;
    }

    public function getPageSurface(): ?Lookup
    {
        return $this->pageSurface;
    }

    public function setPageSurface(?Lookup $pageSurface): static
    {
        $this->pageSurface = $pageSurface;
        return $this;
    }

    /**
     * Surface code (`public` | `cms`); NULL FK resolves to `public`.
     */
    public function getPageSurfaceCode(): string
    {
        return $this->pageSurface?->getLookupCode() ?? 'public';
    }

    public function isHeadless(): ?bool
    {
        return $this->is_headless;
    }

    public function setIsHeadless(bool $is_headless): static
    {
        $this->is_headless = $is_headless;

        return $this;
    }

    public function isOpenAccess(): ?bool
    {
        return $this->is_open_access;
    }

    public function setIsOpenAccess(?bool $is_open_access): static
    {
        $this->is_open_access = $is_open_access;

        return $this;
    }

    /** Kind of this page's type ({@see PageType::getKind()}); null only when the type is missing. */
    public function getKind(): ?PageKind
    {
        return $this->pageType?->getKind();
    }

    /** True when the page type's kind is {@see PageKind::System}. */
    public function isSystem(): bool
    {
        return $this->getKind() === PageKind::System;
    }

    /** True when the page type's kind is {@see PageKind::Settings}. */
    public function isSettings(): bool
    {
        return $this->getKind() === PageKind::Settings;
    }

    /** The journal version the live copy holds; null when the page is not published. */
    public function getPublishedVersion(): ?int
    {
        return $this->publishedVersion;
    }

    /** The snapshot of the live copy as JSON text; null when the page is not published. */
    public function getPublishedJson(): ?string
    {
        return $this->publishedJson;
    }

    /**
     * The snapshot of the live copy decoded; null when the page is not published or the copy is not valid JSON
     * (a page with a broken copy serves its draft rather than nothing).
     *
     * @return array<string, mixed>|null
     */
    public function getPublishedSnapshot(): ?array
    {
        if ($this->publishedJson === null || $this->publishedJson === '') {
            return null;
        }
        $decoded = json_decode($this->publishedJson, true);

        /** @var array<string, mixed>|null $snapshot */
        $snapshot = is_array($decoded) ? $decoded : null;

        return $snapshot;
    }

    /** Whether visitors are served the live copy: both columns are set together, a copy without its version is not served. */
    public function isPublished(): bool
    {
        return $this->publishedVersion !== null && $this->publishedJson !== null && $this->publishedJson !== '';
    }

    /**
     * Put a version live: the snapshot and the journal version it copies, together.
     */
    public function setPublishedCopy(?string $json, ?int $version): static
    {
        $this->publishedJson = $json;
        $this->publishedVersion = $json === null ? null : $version;

        return $this;
    }

    public function getCmsApp(): ?CmsApp
    {
        return $this->cmsApp;
    }

    public function setCmsApp(?CmsApp $cmsApp): static
    {
        $this->cmsApp = $cmsApp;

        return $this;
    }

    /**
     * The draft version as loaded with this entity. It can be older than the row
     * after a write of the same request; read the current value from
     * {@see \App\Service\CMS\Admin\PageDraftVersionService::current()}.
     */
    public function getDraftVersion(): int
    {
        return $this->draftVersion;
    }

    public function getCmsAppRole(): ?string
    {
        return $this->cmsAppRole;
    }

    public function setCmsAppRole(?string $cmsAppRole): static
    {
        $this->cmsAppRole = $cmsAppRole;

        return $this;
    }
}
// ENTITY RULE
