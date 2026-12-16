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
 * Remove the retired record styles (task `2026-12-15-contracts-and-record-styles` P4).
 *
 * No conversion: pages that still use these styles must be rewritten first (D214).
 */
final class Version20261216090000 extends AbstractMigration
{
    /** @var list<string> */
    private const REMOVED_STYLES = [
        'entry-list',
        'entry-record',
        'entry-table',
        'entry-record-delete',
        'entry-record-form',
        'data-container',
    ];

    /**
     * Core fields that were linked only to the removed styles (checked on this
     * install before the migration was written). Shared fields such as
     * `data_table`, `load_record_from` and `scope` stay.
     *
     * @var list<string>
     */
    private const ORPHAN_FIELDS = [
        'add_url',
        'confirmation_cancel',
        'csv_export',
        'delete_entry',
        'delete_modal_body',
        'delete_modal_title',
        'dt_default_order_column',
        'dt_default_order_dir',
        'dt_info',
        'dt_paginate',
        'dt_searching',
        'dt_sortable',
        'edit_url',
        'empty_text',
        'fields_map',
        'filter',
        'fixed_filter',
        'label_delete',
        'load_as_table',
        'selected_columns',
        'show_timestamp',
        'web_table_caption_side',
        'web_table_highlight_on_hover',
        'web_table_sticky_header',
        'web_table_striped',
        'web_table_with_column_borders',
        'web_table_with_row_borders',
        'web_table_with_table_border',
    ];

    public function getDescription(): string
    {
        return 'Delete entry-list, entry-record, entry-table, entry-record-delete, entry-record-form and data-container styles.';
    }

    public function up(Schema $schema): void
    {
        $names = implode(',', array_fill(0, count(self::REMOVED_STYLES), '?'));
        $inUse = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM sections s INNER JOIN styles st ON st.id = s.id_styles WHERE st.name IN ($names)",
            self::REMOVED_STYLES,
        );
        $this->abortIf(
            $inUse > 0,
            'Replace the sections that use entry-list, entry-record, entry-table, entry-record-delete, entry-record-form or data-container first (use data-view, entry-form-list, container).',
        );

        $this->addSql(
            "DELETE r FROM rel_styles_allowed_relationships r INNER JOIN styles s ON s.id = r.id_parent_style WHERE s.name IN ($names)",
            self::REMOVED_STYLES,
        );
        $this->addSql(
            "DELETE r FROM rel_styles_allowed_relationships r INNER JOIN styles s ON s.id = r.id_child_style WHERE s.name IN ($names)",
            self::REMOVED_STYLES,
        );
        $this->addSql(
            "DELETE rfs FROM rel_fields_styles rfs INNER JOIN styles st ON st.id = rfs.id_styles WHERE st.name IN ($names)",
            self::REMOVED_STYLES,
        );
        $this->addSql(
            "DELETE FROM styles WHERE name IN ($names)",
            self::REMOVED_STYLES,
        );

        $fieldNames = implode(',', array_fill(0, count(self::ORPHAN_FIELDS), '?'));
        $this->addSql(
            "DELETE f FROM fields f WHERE f.id_plugins IS NULL AND f.name IN ($fieldNames)"
            . ' AND NOT EXISTS (SELECT 1 FROM rel_fields_styles r WHERE r.id_fields = f.id)'
            . ' AND NOT EXISTS (SELECT 1 FROM rel_fields_page_types r WHERE r.id_fields = f.id)',
            self::ORPHAN_FIELDS,
        );
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }
}
