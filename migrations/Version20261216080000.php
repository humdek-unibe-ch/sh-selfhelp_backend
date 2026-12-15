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
 * One-record mode, CSV export, language preview and loop text columns for
 * `data-view` / `entry-form-list` (task `2026-12-15-contracts-and-record-styles` P3).
 *
 * No section data is converted (D214). The existing fields `load_record_from` and
 * `show_language_preview` are only linked; they are never deleted on down.
 */
final class Version20261216080000 extends AbstractMigration
{
    private const API_VERSION = 'v1';
    private const CONTROLLER = 'App\\Controller\\Api\\V1\\Frontend\\FormListController::';

    /** Routes: name => [path, method, controller method, requirements]. */
    private const ROUTES = [
        'form_list_export' => ['/lists/{section_id}/export', 'GET', 'export', ['section_id' => '\\d+']],
    ];

    /** @var list<string> fields this migration inserts (never load_record_from / show_language_preview). */
    private const NEW_FIELDS = [
        'view_mode',
        'label_not_found',
        'label_export',
        'allow_export',
        'text_length',
    ];

    /**
     * Links this migration adds: style => [field => [default, title, help]].
     *
     * @var array<string, array<string, array{0: string, 1: string, 2: string}>>
     */
    private const LINKS = [
        'data-view' => [
            'view_mode' => [
                'list',
                'What to show',
                'A list shows many records. One record shows a single entry, for example the page of one news article.',
            ],
            'load_record_from' => [
                'record_id',
                'Record from address',
                'Which part of the page address holds the number of the record. For the address /news/7 this is record_id. Add the part to the page address first, for example /news/{record_id}.',
            ],
            'label_not_found' => [
                'This entry is not available.',
                'Text when not found',
                'Shown when the address names no record, or one this page may not show, for example a draft.',
            ],
            'allow_export' => [
                '0',
                'Allow CSV export',
                'Shows a button that downloads the entries as a table file (CSV). The file holds the columns and entries this person sees here, with their search and filters.',
            ],
            'label_export' => [
                'Export CSV',
                'Export button text',
                'Label of the export button.',
            ],
            'show_language_preview' => [
                '0',
                'Show language preview',
                'Shows a language choice above the list, to check how translated entries look in another language. It changes only this list.',
            ],
            'text_length' => [
                '0',
                'Text length',
                'How many characters of each text the list shows. 0 shows the complete text. A shortened text ends with an ellipsis (…). An opened entry and a one-record page always show everything.',
            ],
        ],
        'entry-form-list' => [
            'allow_export' => [
                '0',
                'Allow CSV export',
                'Shows a button that downloads the entries as a table file (CSV). The file holds the columns and entries this person sees here, with their search and filters.',
            ],
            'label_export' => [
                'Export CSV',
                'Export button text',
                'Label of the export button.',
            ],
            'show_language_preview' => [
                '0',
                'Show language preview',
                'Shows a language choice above the list, to check how translated entries look in another language. It changes only this list.',
            ],
            'text_length' => [
                '0',
                'Text length',
                'How many characters of each text the list shows. 0 shows the complete text. A shortened text ends with an ellipsis (…). An opened entry and a one-record page always show everything.',
            ],
        ],
    ];

    /** text_keys of the field `loop` (StructureTexts). */
    private const LOOP_TEXT_KEYS = [
        [
            'items' => 'rows[*]',
            'id' => 'id',
            'texts' => [],
            'children' => [
                [
                    'items' => 'cells[*]',
                    'id' => 'column',
                    'texts' => ['text'],
                    'segment' => 'cell',
                ],
            ],
        ],
    ];

    private const LOOP_HELP = 'The items this section repeats. Use a column in the sections inside as {{column}}.';

    public function getDescription(): string
    {
        return 'One-record mode, CSV export, language preview and loop text columns for data-view and entry-form-list.';
    }

    public function up(Schema $schema): void
    {
        $this->addField('view_mode', 'select', 0, [
            'options' => [
                ['text' => 'A list', 'value' => 'list'],
                ['text' => 'One record', 'value' => 'record'],
            ],
        ]);
        $this->addField('label_not_found', 'text', 1, null);
        $this->addField('label_export', 'text', 1, null);
        $this->addField('allow_export', 'checkbox', 0, null);
        $this->addField('text_length', 'number', 0, null);

        foreach (self::LINKS as $style => $fields) {
            foreach ($fields as $field => [$default, $title, $help]) {
                $this->linkField($style, $field, $default, $title, $help);
            }
        }

        foreach (self::ROUTES as $name => [$path, $method, $action, $requirements]) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::API_VERSION]);
            $this->addSql(
                'INSERT INTO api_routes (route_name, version, path, controller, methods, requirements, params, id_plugins, is_public) VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, 1)',
                [$name, self::API_VERSION, $path, self::CONTROLLER . $action, $method, json_encode($requirements, JSON_THROW_ON_ERROR)],
            );
        }

        $this->addSql(
            "UPDATE fields SET config = JSON_SET(COALESCE(config, JSON_OBJECT()), '$.text_keys', CAST(? AS JSON)) WHERE name = 'loop' AND id_plugins IS NULL",
            [json_encode(self::LOOP_TEXT_KEYS, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
        );
        $this->addSql(
            "UPDATE rel_fields_styles rfs INNER JOIN fields f ON f.id = rfs.id_fields INNER JOIN styles s ON s.id = rfs.id_styles SET rfs.help = ? WHERE f.name = 'loop' AND s.name = 'loop' AND f.id_plugins IS NULL",
            [self::LOOP_HELP],
        );
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::ROUTES) as $name) {
            $this->addSql('DELETE FROM api_routes WHERE route_name = ? AND version = ?', [$name, self::API_VERSION]);
        }

        foreach (self::LINKS as $style => $fields) {
            foreach (array_keys($fields) as $field) {
                $this->addSql(
                    'DELETE rfs FROM rel_fields_styles rfs'
                    . ' INNER JOIN styles s ON s.id = rfs.id_styles'
                    . ' INNER JOIN fields f ON f.id = rfs.id_fields'
                    . ' WHERE s.name = ? AND f.name = ? AND f.id_plugins IS NULL',
                    [$style, $field],
                );
            }
        }

        $placeholders = implode(', ', array_fill(0, count(self::NEW_FIELDS), '?'));
        $this->addSql(
            "DELETE f FROM fields f WHERE f.name IN ($placeholders) AND f.id_plugins IS NULL"
            . ' AND NOT EXISTS (SELECT 1 FROM rel_fields_styles r WHERE r.id_fields = f.id)',
            self::NEW_FIELDS,
        );

        $this->addSql(
            "UPDATE fields SET config = JSON_REMOVE(config, '$.text_keys') WHERE name = 'loop' AND id_plugins IS NULL AND JSON_CONTAINS_PATH(config, 'one', '$.text_keys')",
        );
    }

    /** @param array<string, mixed>|null $config */
    private function addField(string $name, string $type, int $translatable, ?array $config): void
    {
        $this->addSql(
            'INSERT IGNORE INTO fields (name, id_field_types, translatable, config) '
            . 'SELECT ?, ft.id, ?, ? FROM field_types ft WHERE ft.name = ? LIMIT 1',
            [$name, $translatable, $config === null ? null : json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $type],
        );
    }

    private function linkField(string $style, string $field, string $default, string $title, string $help): void
    {
        $this->addSql(
            'INSERT IGNORE INTO rel_fields_styles (id_styles, id_fields, default_value, help, disabled, hidden, title) '
            . 'SELECT s.id, f.id, ?, ?, 0, 0, ? FROM styles s CROSS JOIN fields f WHERE s.name = ? AND f.name = ?',
            [$default, $help, $title, $style, $field],
        );
    }
}
