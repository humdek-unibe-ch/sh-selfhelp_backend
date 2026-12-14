<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * TPF Workbench schema leftovers of the SelfHelp 1 time (fresh databases only, rule 8.4).
 *
 * - `users.id_user_types` loses its DB default: every code path that creates a user sets the
 *   type itself, by code, through `LookupService`.
 * - `validation_codes.id_groups` goes: `validation_code_groups` is the only link between a
 *   registration code and its groups.
 * - `styles.id_render_target` and `pages.id_page_access_types` become NOT NULL: a style always
 *   names the platform it renders on, a page always names the platforms it is served to. The
 *   render target foreign key changes from SET NULL to RESTRICT, as the column cannot be null.
 * - `sections_fields_translation.meta` goes: nothing writes it and nothing reads it.
 *
 * No row is rewritten: a fresh install has every value (the seed files and the earlier
 * migrations write them), so the NOT NULL changes need no back-fill. down() restores the
 * columns and constraints, not data (before 1.0 nothing depends on it).
 *
 * A column that a foreign key uses is changed between dropping and re-adding that key (same
 * name, same rule): MySQL 9.1 refuses to change such a column in place (error 1832), MySQL 8.0
 * accepts both forms.
 */
final class Version20261204175146 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop users.id_user_types default, validation_codes.id_groups and sections_fields_translation.meta; make styles.id_render_target and pages.id_page_access_types NOT NULL.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages DROP FOREIGN KEY `fk_pages_id_page_access_types`');
        $this->addSql('ALTER TABLE pages CHANGE id_page_access_types id_page_access_types INT NOT NULL');
        $this->addSql('ALTER TABLE pages ADD CONSTRAINT `fk_pages_id_page_access_types` FOREIGN KEY (id_page_access_types) REFERENCES lookups (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sections_fields_translation DROP meta');
        $this->addSql('ALTER TABLE styles DROP FOREIGN KEY `fk_styles_id_render_target`');
        $this->addSql('ALTER TABLE styles CHANGE id_render_target id_render_target INT NOT NULL');
        $this->addSql('ALTER TABLE styles ADD CONSTRAINT `fk_styles_id_render_target` FOREIGN KEY (id_render_target) REFERENCES lookups (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE users DROP FOREIGN KEY `fk_users_id_user_types`');
        $this->addSql('ALTER TABLE users CHANGE id_user_types id_user_types INT NOT NULL');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT `fk_users_id_user_types` FOREIGN KEY (id_user_types) REFERENCES lookups (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE validation_codes DROP FOREIGN KEY `fk_validation_codes_id_groups`');
        $this->addSql('DROP INDEX idx_validation_codes_id_groups ON validation_codes');
        $this->addSql('ALTER TABLE validation_codes DROP id_groups');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pages DROP FOREIGN KEY `fk_pages_id_page_access_types`');
        $this->addSql('ALTER TABLE pages CHANGE id_page_access_types id_page_access_types INT DEFAULT NULL');
        $this->addSql('ALTER TABLE pages ADD CONSTRAINT `fk_pages_id_page_access_types` FOREIGN KEY (id_page_access_types) REFERENCES lookups (id) ON UPDATE NO ACTION ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sections_fields_translation ADD meta VARCHAR(10000) DEFAULT NULL');
        $this->addSql('ALTER TABLE styles DROP FOREIGN KEY `fk_styles_id_render_target`');
        $this->addSql('ALTER TABLE styles CHANGE id_render_target id_render_target INT DEFAULT NULL');
        $this->addSql('ALTER TABLE styles ADD CONSTRAINT `fk_styles_id_render_target` FOREIGN KEY (id_render_target) REFERENCES lookups (id) ON UPDATE NO ACTION ON DELETE SET NULL');
        $this->addSql('ALTER TABLE users DROP FOREIGN KEY `fk_users_id_user_types`');
        $this->addSql('ALTER TABLE users CHANGE id_user_types id_user_types INT DEFAULT 72 NOT NULL');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT `fk_users_id_user_types` FOREIGN KEY (id_user_types) REFERENCES lookups (id) ON UPDATE NO ACTION ON DELETE CASCADE');
        $this->addSql('ALTER TABLE validation_codes ADD id_groups INT DEFAULT NULL');
        $this->addSql('ALTER TABLE validation_codes ADD CONSTRAINT `fk_validation_codes_id_groups` FOREIGN KEY (id_groups) REFERENCES `groups` (id) ON UPDATE NO ACTION ON DELETE CASCADE');
        $this->addSql('CREATE INDEX idx_validation_codes_id_groups ON validation_codes (id_groups)');
    }
}
