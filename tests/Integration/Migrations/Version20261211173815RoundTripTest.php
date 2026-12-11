<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Migrations;

use App\Tests\Support\MigrationRoundTripTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Text owner kinds and journal kinds become lookups (D263, task `2026-12-11-text-store-history` part 1, P1-A4).
 *
 * The test seeds the old world (a resource type a plugin added, a text of the core owner `global`, a text of that
 * plugin's items, a version of a record), runs the migration, checks that every row points at the lookup of its kind
 * and that the plugin's kinds are tagged with the plugin, runs `down()`, checks the strings came back and the two
 * lookup groups are gone, and applies the migration again.
 */
#[Group('migration')]
final class Version20261211173815RoundTripTest extends MigrationRoundTripTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261211173815';
    private const PREVIOUS = 'DoctrineMigrations\\Version20261210101758';
    private const PLUGIN = 'qa-mig-kinds';

    public function testOwnerAndJournalKindsBecomeLookupsAndBack(): void
    {
        $this->migrate(self::PREVIOUS);
        $this->assertOldSchema();
        $this->seedOldWorld();

        $this->migrate(self::VERSION);
        $this->assertConverted();

        $this->migrate('prev');
        $this->assertOldSchema();
        $this->assertRestored();

        // What came back converts again, to the same
        $this->migrate(self::VERSION);
        $this->assertConverted();
        $this->migrate('latest');
        $this->assertSchemaInSync('after the text owner kind and journal kind migration round trip');
    }

    private function assertOldSchema(): void
    {
        self::assertSame(1, $this->columnCount('texts', 'owner_kind'));
        self::assertSame(0, $this->columnCount('texts', 'id_text_owner_kinds'));
        self::assertSame(1, $this->columnCount('revisions', 'kind'));
        self::assertSame(0, $this->columnCount('revisions', 'id_revision_kinds'));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code IN ('textOwnerKinds', 'revisionKinds')"));
    }

    private function seedOldWorld(): void
    {
        $this->execSql(
            'INSERT INTO plugins (plugin_id, name, version, plugin_api_version, manifest_json, capabilities_json, installed_at, updated_at)'
            . " VALUES ('" . self::PLUGIN . "', 'QA kinds', '1.0.0', '0.2.0', '{}', '[]', NOW(), NOW())"
        );
        $this->execSql(
            "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description, id_plugins) SELECT 'resourceTypes', 'qa_item', 'QA item', 'A plugin resource type', p.id "
            . "FROM plugins p WHERE p.plugin_id = '" . self::PLUGIN . "'"
        );
        $this->execSql(
            'INSERT INTO texts (owner_kind, owner_id, text_key, id_languages, content, updated_at) VALUES '
            . "('global', 0, 'qa_mig_site', 1, 'Meine Seite', UTC_TIMESTAMP()), "
            . "('res:qa_item', 990002, 'label', 1, 'Ein Ding', UTC_TIMESTAMP())"
        );
        $this->execSql(
            'INSERT INTO revisions (kind, item_id, version, scope_key, created_at, actor_kind, id_sources, id_operations, writer, is_checkpoint) '
            . "SELECT 'record', 990003, 1, 'record:990003', NOW(), 'system', src.id, op.id, 'test', 0 "
            . 'FROM lookups src, lookups op '
            . "WHERE src.type_code = 'dataRevisionSources' AND src.lookup_code = 'translation' "
            . "AND op.type_code = 'dataRevisionOperations' AND op.lookup_code = 'create'",
        );
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM revisions WHERE kind = 'record' AND item_id = 990003"), 'The version is seeded.');
    }

    private function assertConverted(): void
    {
        self::assertSame(0, $this->columnCount('texts', 'owner_kind'));
        self::assertSame(0, $this->columnCount('revisions', 'kind'));

        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM texts WHERE owner_id = 0 AND text_key = 'qa_mig_site' AND content = 'Meine Seite' "
            . "AND (SELECT lookup_code FROM lookups WHERE id = id_text_owner_kinds) = 'global'"
        ), 'The text of the core owner points at the lookup `global`.');
        self::assertSame(1, $this->queryInt(
            "SELECT COUNT(*) FROM texts WHERE owner_id = 990002 AND text_key = 'label' AND content = 'Ein Ding' "
            . "AND (SELECT lookup_code FROM lookups WHERE id = id_text_owner_kinds) = 'res:qa_item'"
        ), 'The text of the plugin item points at the lookup `res:qa_item`.');
        self::assertSame(1, $this->queryInt(
            'SELECT COUNT(*) FROM revisions WHERE item_id = 990003 AND version = 1 '
            . "AND (SELECT lookup_code FROM lookups WHERE id = id_revision_kinds) = 'record'"
        ), 'The version points at the lookup `record`.');

        // The core kinds, and the plugin's kind in both groups tagged with the plugin
        self::assertSame(8, $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code = 'textOwnerKinds' AND id_plugins IS NULL"));
        self::assertSame(13, $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code = 'revisionKinds' AND id_plugins IS NULL"));
        self::assertSame(2, $this->queryInt(
            "SELECT COUNT(*) FROM lookups l INNER JOIN plugins p ON p.id = l.id_plugins WHERE l.type_code IN ('textOwnerKinds', 'revisionKinds') "
            . "AND l.lookup_code = 'res:qa_item' AND p.plugin_id = '" . self::PLUGIN . "'"
        ));
        self::assertSame(0, $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code IN ('textOwnerKinds', 'revisionKinds') AND lookup_code IN ('res:group', 'res:data_table', 'res:pages', 'res:asset', 'res:action')"), 'A core resource type gets no derived kind.');
    }

    private function assertRestored(): void
    {
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'global' AND owner_id = 0 AND text_key = 'qa_mig_site' AND content = 'Meine Seite'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM texts WHERE owner_kind = 'res:qa_item' AND owner_id = 990002 AND text_key = 'label' AND content = 'Ein Ding'"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM revisions WHERE kind = 'record' AND item_id = 990003 AND version = 1"));
        self::assertSame(1, $this->queryInt("SELECT COUNT(*) FROM lookups WHERE type_code = 'resourceTypes' AND lookup_code = 'qa_item'"), 'The resource type of the plugin stays.');
    }

    private function columnCount(string $table, string $column): int
    {
        return $this->queryInt("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}'");
    }
}
