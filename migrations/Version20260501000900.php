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

/**
 * Seed migration: global mail configuration page (`tpfwb-mail-config`) plus the
 * fields and default English + German translations that drive the TPF Workbench
 * mail subsystem.
 *
 * What this migration adds:
 *   - `page_types` row: `mail_config`.
 *   - `pages` row: `tpfwb-mail-config` (configuration page, no parent).
 *   - `fields` rows:
 *       * Global sender properties (`mail_from_email`, `mail_from_name`,
 *         `mail_reply_to`, `mail_is_html`) — non-translatable, language id 1.
 *       * Per-type subject + body fields for 2FA, confirmation, welcome,
 *         and password-recovery — translatable.
 *   - `rel_fields_page_types` rows linking every field to the new page type,
 *     with admin-facing title + help text describing the supported
 *     `{{placeholders}}` (sourced from {@see self::FIELD_METADATA}).
 *   - `pages_fields_translation` rows:
 *       * Global sender defaults (props) sourced from
 *         {@see MailTemplateDefaults::FROM_EMAIL} / `FROM_NAME` / `REPLY_TO` /
 *         `IS_HTML`.
 *
 * It once also seeded the subject and body texts. Those are system texts now
 * (`config/texts/mail.yaml`, read by {@see \App\Service\Auth\MailTemplateService}
 * through the system text resolver), so a fresh install no longer seeds them here,
 * and a later migration deletes the subject and body fields.
 *
 * Depends on:
 *   - Version20260501000000 (schema: pages, fields, languages, …).
 *   - Version20260501000100 (seed: lookups, languages, page_types).
 *   - Version20260501000200 (seed: fields, field_types).
 */
final class Version20260501000900 extends AbstractMigration
{
    /**
     * The locale of the language-independent language of that time (the row the sender properties were stored under).
     * The migration keeps it here: the live code no longer has such a language.
     */
    private const PROPS_LOCALE = 'all';

    /**
     * The fields of the page with their editor title and help, as they were when this migration was written.
     * The subject and body texts it once seeded are system texts now (`config/texts/mail.yaml`); the migration
     * that deleted their fields removes these links again.
     *
     * @var array<string, array{title: string, help: string}>
     */
    private const FIELD_METADATA = [
        'mail_from_email' => [
            'title' => 'Mail: From Email',
            'help' => 'Sender email address shown in the From header. Defaults to tpfwb@unibe.ch when left empty.',
        ],
        'mail_from_name' => [
            'title' => 'Mail: From Name',
            'help' => 'Display name shown next to the From email. Defaults to "TPF Workbench Platform" when left empty.',
        ],
        'mail_reply_to' => [
            'title' => 'Mail: Reply-To',
            'help' => 'Reply-To email address. Defaults to the From email when left empty.',
        ],
        'mail_is_html' => [
            'title' => 'Mail: HTML Enabled',
            'help' => 'When checked, emails are sent as HTML. When unchecked, the body is sent as plain text and any HTML tags are visible to the recipient.',
        ],
        'mail_2fa_subject' => [
            'title' => '2FA: Subject',
            'help' => 'Subject line of the 2FA email. Available placeholders: {{system.user_name}}, {{system.user_code}}.',
        ],
        'mail_2fa_body' => [
            'title' => '2FA: Body',
            'help' => 'Body of the 2FA email. Available placeholders: {{system.user_name}} (full name or email fallback), {{system.user_code}} (6-digit verification code).',
        ],
        'mail_confirm_subject' => [
            'title' => 'Confirmation: Subject',
            'help' => 'Subject line of the account confirmation email. Available placeholders: {{system.user_name}}, {{system.special.activation_link}}.',
        ],
        'mail_confirm_body' => [
            'title' => 'Confirmation: Body',
            'help' => 'Body of the account confirmation email. Available placeholders: {{system.user_name}} (full name or email fallback), {{system.special.activation_link}} (one-time activation link, valid for 24 hours).',
        ],
        'mail_welcome_subject' => [
            'title' => 'Welcome: Subject',
            'help' => 'Subject line of the welcome email sent after account validation. Available placeholders: {{system.user_name}}, {{system.special.platform_link}}.',
        ],
        'mail_welcome_body' => [
            'title' => 'Welcome: Body',
            'help' => 'Body of the welcome email. Available placeholders: {{system.user_name}} (full name or email fallback), {{system.special.platform_link}} (link to the platform home).',
        ],
        'mail_recovery_subject' => [
            'title' => 'Recovery: Subject',
            'help' => 'Subject line of the password recovery email. Available placeholders: {{system.user_name}}, {{system.special.reset_link}}.',
        ],
        'mail_recovery_body' => [
            'title' => 'Recovery: Body',
            'help' => 'Body of the password recovery email. Available placeholders: {{system.user_name}} (full name or email fallback), {{system.special.reset_link}} (one-time reset link, valid for 1 hour).',
        ],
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
        return 'Seed mail configuration page (tpfwb-mail-config) with fields, hints and default English + German content.';
    }

    public function up(Schema $schema): void
    {
        $this->seedPageType();
        $this->seedPage();
        $this->seedFields();
        $this->seedPageTypeFieldLinks();
        $this->seedGlobalSenderDefaults();
    }

    public function down(Schema $schema): void
    {
        $pageKeyword = MailTemplateDefaults::PAGE_KEYWORD;
        $pageType    = MailTemplateDefaults::PAGE_TYPE;
        $fieldNames  = $this->allFieldNames();
        $fieldList   = "'" . implode("','", $fieldNames) . "'";

        // Drop translations on the page first (cascades from the page would also work,
        // but we keep this explicit so the down migration is safe even if the page row
        // is left behind by a previous partial up()).
        $this->addSql("
            DELETE FROM pages_fields_translation
            WHERE id_pages = (SELECT id FROM pages WHERE keyword = '{$pageKeyword}' LIMIT 1)
              AND id_fields IN (SELECT id FROM fields WHERE name IN ({$fieldList}))
        ");

        $this->addSql("
            DELETE FROM rel_fields_page_types
            WHERE id_page_types = (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1)
              AND id_fields IN (SELECT id FROM fields WHERE name IN ({$fieldList}))
        ");

        $this->addSql("DELETE FROM pages WHERE keyword = '{$pageKeyword}'");
        $this->addSql("DELETE FROM fields WHERE name IN ({$fieldList})");
        $this->addSql("DELETE FROM page_types WHERE name = '{$pageType}'");
    }

    private function seedPageType(): void
    {
        $name = MailTemplateDefaults::PAGE_TYPE;
        $this->addSql("INSERT IGNORE INTO page_types (name) VALUES ('{$name}')");
    }

    private function seedPage(): void
    {
        $keyword  = MailTemplateDefaults::PAGE_KEYWORD;
        $pageType = MailTemplateDefaults::PAGE_TYPE;

        $this->addSql("
            INSERT IGNORE INTO pages (
                `keyword`,
                `url`,
                `id_parent_page`,
                `is_headless`,
                `nav_position`,
                `footer_position`,
                `id_page_types`,
                `id_page_access_types`,
                `is_open_access`,
                `is_system`,
                `id_published_page_versions`
            ) VALUES (
                '{$keyword}',
                NULL,
                NULL,
                0,
                NULL,
                NULL,
                (SELECT id FROM page_types WHERE name = '{$pageType}' LIMIT 1),
                (SELECT id FROM lookups WHERE type_code = 'pageAccessTypes' AND lookup_code = 'mobile_and_web' LIMIT 1),
                0,
                0,
                NULL
            )
        ");
    }

    private function seedFields(): void
    {
        // Global sender configuration (props, never translated).
        $this->addSql("
            INSERT IGNORE INTO fields (name, id_field_types, display) VALUES
            ('mail_from_email', (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 0),
            ('mail_from_name',  (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 0),
            ('mail_reply_to',   (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 0),
            ('mail_is_html',    (SELECT id FROM field_types WHERE name = 'checkbox' LIMIT 1), 0)
        ");

        // Per-type subject + body (translatable).
        $this->addSql("
            INSERT IGNORE INTO fields (name, id_field_types, display) VALUES
            ('mail_2fa_subject',      (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 1),
            ('mail_2fa_body',         (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1),
            ('mail_confirm_subject',  (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 1),
            ('mail_confirm_body',     (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1),
            ('mail_recovery_subject', (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 1),
            ('mail_recovery_body',    (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1),
            ('mail_welcome_subject',  (SELECT id FROM field_types WHERE name = 'text'     LIMIT 1), 1),
            ('mail_welcome_body',     (SELECT id FROM field_types WHERE name = 'textarea' LIMIT 1), 1)
        ");
    }

    private function seedPageTypeFieldLinks(): void
    {
        $pageType = MailTemplateDefaults::PAGE_TYPE;

        foreach (self::FIELD_METADATA as $fieldName => $meta) {
            $title = $this->escape($meta['title']);
            $help  = $this->escape($meta['help']);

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

    private function seedGlobalSenderDefaults(): void
    {
        $keyword = MailTemplateDefaults::PAGE_KEYWORD;
        $propsLocale = self::PROPS_LOCALE;

        $globals = [
            'mail_from_email' => MailTemplateDefaults::FROM_EMAIL,
            'mail_from_name'  => MailTemplateDefaults::FROM_NAME,
            'mail_reply_to'   => MailTemplateDefaults::REPLY_TO,
            'mail_is_html'    => MailTemplateDefaults::IS_HTML ? '1' : '0',
        ];

        foreach ($globals as $fieldName => $value) {
            $escaped = $this->escape($value);
            $this->addSql("
                INSERT IGNORE INTO pages_fields_translation (id_pages, id_fields, id_languages, content)
                VALUES (
                    (SELECT id FROM pages WHERE keyword = '{$keyword}' LIMIT 1),
                    (SELECT id FROM fields WHERE name = '{$fieldName}' LIMIT 1),
                    (SELECT id FROM languages WHERE locale = '{$propsLocale}' LIMIT 1),
                    '{$escaped}'
                )
            ");
        }
    }

    /**
     * Minimal MySQL string-literal escape for inline INSERTs. We use this
     * because Doctrine migrations expect a single SQL string per addSql call.
     */
    private function escape(string $value): string
    {
        return str_replace(
            ['\\', "'"],
            ['\\\\', "''"],
            $value
        );
    }

    /**
     * @return list<string>
     */
    private function allFieldNames(): array
    {
        return array_keys(self::FIELD_METADATA);
    }
}
