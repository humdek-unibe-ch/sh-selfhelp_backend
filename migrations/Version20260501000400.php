<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

require_once __DIR__ . '/SeedFilesTrait.php';

/**
 * Seed migration: system pages, sections, page ACLs, page-level fields.
 *
 * Materializes the system pages the frontend resolves at boot (login,
 * two-factor-authentication, reset_password, validate, home, missing,
 * no_access, no_access_guest, agb, impressum, disclaimer, tpfwb-global-css,
 * tpfwb-global-values, tpfwb-cms-preferences) plus their sections and the default
 * group ACL rows (admin/therapist/subject). The rows live in the TPF Workbench
 * seed files `db/seed/<table>.sql`, loaded through {@see SeedFilesTrait}.
 *
 * The `profile` page is not seeded here: `Version20260520120000` creates it.
 *
 * The system pages that must be reachable without a session (login form,
 * password reset, 2FA challenge, the 404 / 403 pages themselves, legal pages)
 * carry `is_open_access = 1` in `db/seed/pages.sql`.
 *
 * Depends on:
 *   - Version20260501000000_CanonicalBaseline (schema)
 *   - Version20260501000100_SeedReferenceData (page_types, groups)
 *   - Version20260501000200_SeedFieldsAndStyles (fields, styles, rel_fields_styles)
 *   - Version20260501000300_SeedApiRoutes (no direct dep, but ordering is convention)
 */
final class Version20260501000400 extends AbstractMigration
{
    use SeedFilesTrait;

    public function getDescription(): string
    {
        return 'Seed system pages, sections, page field translations, page ACLs.';
    }

    public function up(Schema $schema): void
    {
        $this->seedTable('pages');
        $this->seedTable('sections');
        $this->seedTable('rel_pages_sections');
        $this->seedTable('sections_fields_translation');
        $this->seedTable('pages_fields_translation');
        $this->seedTable('page_acl_groups');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM `page_acl_groups`');
        $this->addSql('DELETE FROM `pages_fields_translation`');
        $this->addSql('DELETE FROM `sections_fields_translation`');
        $this->addSql('DELETE FROM `rel_sections_hierarchy`');
        $this->addSql('DELETE FROM `rel_pages_sections`');
        $this->addSql('DELETE FROM `sections`');
        $this->addSql('DELETE FROM `pages`');
    }
}
