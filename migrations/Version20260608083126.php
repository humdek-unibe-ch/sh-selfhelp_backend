<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Service\Auth\MailTemplateDefaults;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260608083126 extends AbstractMigration
{
    /**
     * The editor title and help of the two fields, as they were when this migration was written. The texts it once
     * seeded are system texts now (`config/texts/mail.yaml`).
     *
     * @var array<string, array{title: string, help: string}>
     */
    private const FIELD_METADATA = [
        'mail_password_changed_subject' => [
            'title' => 'Password Changed: Subject',
            'help' => 'Subject line of the password-changed confirmation email. Available placeholders: {{system.user_name}}, {{system.special.platform_link}}.',
        ],
        'mail_password_changed_body' => [
            'title' => 'Password Changed: Body',
            'help' => 'Body of the password-changed confirmation email. Available placeholders: {{system.user_name}} (full name or email fallback), {{system.special.platform_link}} (link to the platform home/login).',
        ],
    ];

    public function getDescription(): string
    {
        return 'Add password-changed confirmation mail fields to tpfwb-mail-config and seed en-GB/de-CH defaults.';
    }

    public function up(Schema $schema): void
    {
        $pageType = MailTemplateDefaults::PAGE_TYPE;
        $keyword = MailTemplateDefaults::PAGE_KEYWORD;

        $this->addSql("
            INSERT IGNORE INTO fields (name, id_field_types, display) VALUES
            ('mail_password_changed_subject', (SELECT id FROM field_types WHERE name = 'text' LIMIT 1), 1),
            ('mail_password_changed_body',    (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1)
        ");

        foreach ([
            'mail_password_changed_subject',
            'mail_password_changed_body',
        ] as $fieldName) {
            $meta = self::FIELD_METADATA[$fieldName];
            $title = $this->escape($meta['title']);
            $help = $this->escape($meta['help']);

            $this->addSql("
                INSERT IGNORE INTO rel_fields_page_types (id_page_types, id_fields, title, help)
                VALUES (
                    (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1),
                    (SELECT id FROM fields WHERE name = '{$fieldName}' LIMIT 1),
                    '{$title}',
                    '{$help}'
                )
            ");
        }

    }

    public function down(Schema $schema): void
    {
        $this->addSql("
            DELETE FROM pages_fields_translation
            WHERE id_pages = (SELECT id FROM pages WHERE keyword = '" . MailTemplateDefaults::PAGE_KEYWORD . "' LIMIT 1)
              AND id_fields IN (
                SELECT id FROM fields WHERE name IN ('mail_password_changed_subject', 'mail_password_changed_body')
              )
        ");

        $this->addSql("
            DELETE FROM rel_fields_page_types
            WHERE id_page_types = (SELECT id FROM page_types WHERE name = '" . MailTemplateDefaults::PAGE_TYPE . "' LIMIT 1)
              AND id_fields IN (
                SELECT id FROM fields WHERE name IN ('mail_password_changed_subject', 'mail_password_changed_body')
              )
        ");

        $this->addSql("DELETE FROM fields WHERE name IN ('mail_password_changed_subject', 'mail_password_changed_body')");
    }

    private function escape(string $value): string
    {
        return str_replace(
            ['\\', "'"],
            ['\\\\', "''"],
            $value
        );
    }
}
