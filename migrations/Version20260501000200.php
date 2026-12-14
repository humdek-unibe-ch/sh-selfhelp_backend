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
 * Seed migration: fields + styles catalog.
 *
 * Inserts the fields, styles and their join-table links required to render
 * every component the frontend may produce.
 *
 * This is the largest seed in terms of row count. The rows live in the
 * TPF Workbench seed files `db/seed/<table>.sql` (`fields`, `styles`,
 * `rel_fields_styles`, `rel_styles_allowed_relationships`,
 * `rel_fields_page_types`), loaded through {@see SeedFilesTrait}.
 *
 * Depends on:
 *   - Version20260501000000_CanonicalBaseline (schema)
 *   - Version20260501000100_SeedReferenceData (field_types, style_groups, page_types)
 */
final class Version20260501000200 extends AbstractMigration
{
    use SeedFilesTrait;

    public function getDescription(): string
    {
        return 'Seed fields and styles catalog: fields, styles, rel_fields_styles, rel_styles_allowed_relationships, rel_fields_page_types.';
    }

    public function up(Schema $schema): void
    {
        // fields first (rel_fields_styles references it)
        $this->seedTable('fields');
        $this->seedTable('styles');
        $this->seedTable('rel_fields_styles');
        $this->seedTable('rel_styles_allowed_relationships');
        $this->seedTable('rel_fields_page_types');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM `rel_fields_page_types`');
        $this->addSql('DELETE FROM `rel_styles_allowed_relationships`');
        $this->addSql('DELETE FROM `rel_fields_styles`');
        $this->addSql('DELETE FROM `styles`');
        $this->addSql('DELETE FROM `fields`');
    }
}
