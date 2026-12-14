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
 * Seed migration: API routes + route-permission links.
 *
 * Materializes every row that `ApiRouteLoader` needs to register
 * the CMS API under `/cms-api/v1`. Without this seed the backend boots
 * with an empty route table and every API call returns 404.
 *
 * The rows live in the TPF Workbench seed files `db/seed/api_routes.sql` and
 * `db/seed/rel_api_routes_permissions.sql`, loaded through
 * {@see SeedFilesTrait}. They hold every route of this seed, including the ones
 * that were once added by separate route migrations (`pages_get_by_keyword`,
 * `admin_styles_schema_get`, `admin_ai_section_prompt_template_get`,
 * `auth_events_stream_v1`, `admin_pages_bulk_remove_sections`,
 * `admin_users_stop_impersonate_v1`, `admin_sections_delete`).
 *
 * Depends on:
 *   - Version20260501000000_CanonicalBaseline (schema)
 *   - Version20260501000100_SeedReferenceData (permissions)
 */
final class Version20260501000300 extends AbstractMigration
{
    use SeedFilesTrait;

    public function getDescription(): string
    {
        return 'Seed api_routes and rel_api_routes_permissions.';
    }

    public function up(Schema $schema): void
    {
        $this->seedTable('api_routes');
        $this->seedTable('rel_api_routes_permissions');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM `rel_api_routes_permissions`');
        $this->addSql('DELETE FROM `api_routes`');
    }
}
