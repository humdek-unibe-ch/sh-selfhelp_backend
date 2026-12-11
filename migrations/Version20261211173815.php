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
 * Text owner kinds and journal kinds become lookups (D263, F648; task `2026-12-11-text-store-history`, part 1).
 *
 * - `texts.owner_kind` (a free string) becomes `texts.id_text_owner_kinds`, a lookup of the group `textOwnerKinds`.
 * - `revisions.kind` (a free string) becomes `revisions.id_revision_kinds`, a lookup of the group `revisionKinds`.
 * - Both foreign keys have no `ON DELETE`: the database refuses to delete a kind a text or a version still uses, so a
 *   delete path that forgets its texts or history fails loudly.
 * - The core kinds are inserted here; for every resource type a plugin added, a `res:<type>` row in both groups,
 *   tagged with that plugin (later installs: `PluginCatalogueSynchronizer`).
 *
 * A text or version whose kind no row covers stops the migration. `down()` brings the string columns back.
 *
 * Created with the migration generator and completed by hand.
 */
final class Version20261211173815 extends AbstractMigration
{
    /** @var array<string, string> code => value */
    private const TEXT_OWNER_KINDS = [
        'section' => 'Section',
        'page' => 'Page',
        'navigation_item' => 'Menu item',
        'navigation_settings' => 'Navigation settings',
        'action' => 'Action',
        'asset' => 'Asset',
        'global' => 'Global values',
        'system' => 'System texts',
    ];

    /** @var array<string, string> code => value */
    private const REVISION_KINDS = [
        'record' => 'Record',
        'page' => 'Page',
        'page_access' => 'Page access',
        'action' => 'Action',
        'asset' => 'Asset',
        'group' => 'Group',
        'role' => 'Role',
        'membership' => 'Membership',
        'navigation_item' => 'Menu item',
        'navigation_menu' => 'Menu',
        'navigation_settings' => 'Navigation settings',
        'global_values' => 'Global values',
        'system_texts' => 'System texts',
    ];

    /** The core `resourceTypes` codes; every other code was added by a plugin. */
    private const CORE_RESOURCE_TYPES = ['group', 'data_table', 'pages', 'asset', 'action'];

    public function getDescription(): string
    {
        return 'Text owner kinds and journal kinds become lookups (D263)';
    }

    public function up(Schema $schema): void
    {
        $this->abortOnUnknownKinds();

        // --- The lookup rows -----------------------------------------------------------------------------------------
        foreach (self::TEXT_OWNER_KINDS as $code => $value) {
            $this->addSql(
                "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES ('textOwnerKinds', ?, ?, 'Owner kind of a text in the text store')",
                [$code, $value],
            );
        }
        foreach (self::REVISION_KINDS as $code => $value) {
            $this->addSql(
                "INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description) VALUES ('revisionKinds', ?, ?, 'Kind of item in the revision journal')",
                [$code, $value],
            );
        }
        $core = $this->quotedList(self::CORE_RESOURCE_TYPES);
        foreach (['textOwnerKinds' => 'Texts of the items of plugin resource type ', 'revisionKinds' => 'History of the items of plugin resource type '] as $group => $description) {
            $this->addSql(
                'INSERT INTO lookups (type_code, lookup_code, lookup_value, lookup_description, id_plugins) '
                . "SELECT ?, CONCAT('res:', l.lookup_code), l.lookup_value, CONCAT(?, l.lookup_code), l.id_plugins "
                . "FROM lookups l WHERE l.type_code = 'resourceTypes' AND l.lookup_code NOT IN ($core)",
                [$group, $description],
            );
        }

        // --- texts ---------------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE texts ADD id_text_owner_kinds INT DEFAULT NULL');
        $this->addSql("UPDATE texts t JOIN lookups l ON l.type_code = 'textOwnerKinds' AND l.lookup_code = t.owner_kind SET t.id_text_owner_kinds = l.id");
        $this->addSql('ALTER TABLE texts DROP INDEX uq_texts_owner_key_language, DROP INDEX idx_texts_owner');
        $this->addSql('ALTER TABLE texts MODIFY id_text_owner_kinds INT NOT NULL, DROP owner_kind');
        $this->addSql('CREATE UNIQUE INDEX uq_texts_owner_key_language ON texts (id_text_owner_kinds, owner_id, text_key, id_languages)');
        $this->addSql('CREATE INDEX idx_texts_owner ON texts (id_text_owner_kinds, owner_id)');
        $this->addSql('ALTER TABLE texts ADD CONSTRAINT fk_texts_id_text_owner_kinds FOREIGN KEY (id_text_owner_kinds) REFERENCES lookups (id)');

        // --- revisions -----------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE revisions ADD id_revision_kinds INT DEFAULT NULL');
        $this->addSql("UPDATE revisions r JOIN lookups l ON l.type_code = 'revisionKinds' AND l.lookup_code = r.kind SET r.id_revision_kinds = l.id");
        $this->addSql('ALTER TABLE revisions DROP INDEX uq_revisions_kind_item_version, DROP INDEX idx_revisions_kind_item_created_at');
        $this->addSql('ALTER TABLE revisions MODIFY id_revision_kinds INT NOT NULL, DROP kind');
        $this->addSql('CREATE UNIQUE INDEX uq_revisions_kind_item_version ON revisions (id_revision_kinds, item_id, version)');
        $this->addSql('CREATE INDEX idx_revisions_kind_item_created_at ON revisions (id_revision_kinds, item_id, created_at)');
        $this->addSql('ALTER TABLE revisions ADD CONSTRAINT fk_revisions_id_revision_kinds FOREIGN KEY (id_revision_kinds) REFERENCES lookups (id)');
    }

    public function down(Schema $schema): void
    {
        // --- texts ---------------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE texts ADD owner_kind VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL');
        $this->addSql('UPDATE texts t JOIN lookups l ON l.id = t.id_text_owner_kinds SET t.owner_kind = l.lookup_code');
        $this->addSql('ALTER TABLE texts MODIFY owner_kind VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        $this->addSql('ALTER TABLE texts DROP FOREIGN KEY fk_texts_id_text_owner_kinds');
        $this->addSql('ALTER TABLE texts DROP INDEX uq_texts_owner_key_language, DROP INDEX idx_texts_owner');
        $this->addSql('ALTER TABLE texts DROP id_text_owner_kinds');
        $this->addSql('CREATE UNIQUE INDEX uq_texts_owner_key_language ON texts (owner_kind, owner_id, text_key, id_languages)');
        $this->addSql('CREATE INDEX idx_texts_owner ON texts (owner_kind, owner_id)');

        // --- revisions -----------------------------------------------------------------------------------------------
        $this->addSql('ALTER TABLE revisions ADD kind VARCHAR(64) DEFAULT NULL');
        $this->addSql('UPDATE revisions r JOIN lookups l ON l.id = r.id_revision_kinds SET r.kind = l.lookup_code');
        $this->addSql('ALTER TABLE revisions MODIFY kind VARCHAR(64) NOT NULL');
        $this->addSql('ALTER TABLE revisions DROP FOREIGN KEY fk_revisions_id_revision_kinds');
        $this->addSql('ALTER TABLE revisions DROP INDEX uq_revisions_kind_item_version, DROP INDEX idx_revisions_kind_item_created_at');
        $this->addSql('ALTER TABLE revisions DROP id_revision_kinds');
        $this->addSql('CREATE UNIQUE INDEX uq_revisions_kind_item_version ON revisions (kind, item_id, version)');
        $this->addSql('CREATE INDEX idx_revisions_kind_item_created_at ON revisions (kind, item_id, created_at)');

        $this->addSql("DELETE FROM lookups WHERE type_code IN ('textOwnerKinds', 'revisionKinds')");
    }

    /** Stop before any change when a text or a version carries a kind the new rows would not cover. */
    private function abortOnUnknownKinds(): void
    {
        $pluginKind = "EXISTS (SELECT 1 FROM lookups l WHERE l.type_code = 'resourceTypes' AND l.lookup_code NOT IN ("
            . $this->quotedList(self::CORE_RESOURCE_TYPES) . ") AND CONCAT('res:', l.lookup_code) = %s)";
        $unknownOwnerKinds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT t.owner_kind FROM texts t WHERE t.owner_kind NOT IN (' . $this->quotedList(array_keys(self::TEXT_OWNER_KINDS)) . ') '
            . 'AND NOT ' . sprintf($pluginKind, 't.owner_kind')
        );
        $unknownRevisionKinds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT r.kind FROM revisions r WHERE r.kind NOT IN (' . $this->quotedList(array_keys(self::REVISION_KINDS)) . ') '
            . 'AND NOT ' . sprintf($pluginKind, 'r.kind')
        );
        $unknown = array_map(strval(...), array_merge($unknownOwnerKinds, $unknownRevisionKinds));
        $this->abortIf($unknown !== [], 'Unknown kinds, register them first: ' . implode(', ', $unknown));
    }

    /** @param list<string> $codes */
    private function quotedList(array $codes): string
    {
        return implode(', ', array_map(fn (string $code): string => $this->connection->quote($code), $codes));
    }
}
