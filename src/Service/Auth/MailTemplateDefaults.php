<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Auth;

/**
 * The constants of the mail subsystem: the default sender (from email, from name, reply-to, HTML), the mail types,
 * the `tpfwb-mail-config` page with the editor metadata of its four sender properties.
 *
 * The subject and body of every type are system texts (`config/texts/mail.yaml`, keys `mail.<type>.subject` and
 * `mail.<type>.body`), read by {@see MailTemplateService}.
 */
final class MailTemplateDefaults
{
    public const FROM_EMAIL = 'tpfwb@unibe.ch';
    public const FROM_NAME = 'TPF Workbench Platform';
    public const REPLY_TO = 'tpfwb@unibe.ch';
    public const IS_HTML = true;

    public const TYPE_2FA = 'mail_2fa';
    public const TYPE_CONFIRM = 'mail_confirm';
    public const TYPE_WELCOME = 'mail_welcome';
    public const TYPE_RECOVERY = 'mail_recovery';
    public const TYPE_PASSWORD_CHANGED = 'mail_password_changed';

    public const TYPES = [
        self::TYPE_2FA,
        self::TYPE_CONFIRM,
        self::TYPE_WELCOME,
        self::TYPE_RECOVERY,
        self::TYPE_PASSWORD_CHANGED,
    ];

    public const PAGE_KEYWORD = 'tpfwb-mail-config';
    public const PAGE_TYPE = 'mail_config';

    /**
     * @var array<string, array{title: string, help: string}>
     */
    public const FIELD_METADATA = [
        'mail_from_email' => [
            'title' => 'Mail: From Email',
            'help' => 'Sender email address shown in the From header. Defaults to ' . self::FROM_EMAIL . ' when left empty.',
        ],
        'mail_from_name' => [
            'title' => 'Mail: From Name',
            'help' => 'Display name shown next to the From email. Defaults to "' . self::FROM_NAME . '" when left empty.',
        ],
        'mail_reply_to' => [
            'title' => 'Mail: Reply-To',
            'help' => 'Reply-To email address. Defaults to the From email when left empty.',
        ],
        'mail_is_html' => [
            'title' => 'Mail: HTML Enabled',
            'help' => 'When checked, emails are sent as HTML. When unchecked, the body is sent as plain text and any HTML tags are visible to the recipient.',
        ],
    ];

    private function __construct()
    {
    }
}
