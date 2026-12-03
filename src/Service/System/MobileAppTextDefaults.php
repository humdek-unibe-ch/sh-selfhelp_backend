<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\System;

/**
 * English code defaults and CMS field metadata for the mobile app texts page
 * (`sh-mobile-config`). Runtime falls back here when a stored text is empty.
 */
final class MobileAppTextDefaults
{
    public const PAGE_KEYWORD = 'sh-mobile-config';
    public const PAGE_TYPE = 'mobile_config';

    /** Payload key => English default. */
    public const TEXTS = [
        'update_required_title' => 'Update required',
        'update_required_text' => 'Please update the app to continue.',
        'update_required_checking' => 'Checking for an update…',
        'update_required_store_button' => 'Open store',
        'update_required_try_again_button' => 'Try again',
        'update_available_title' => 'Update available',
        'update_available_text' => 'A new version of the app is available.',
        'update_available_store_button' => 'Open store',
        'update_available_dismiss_button' => 'Dismiss for this session',
    ];

    /** Field name => payload key. */
    public const FIELD_KEYS = [
        'mobile_update_required_title' => 'update_required_title',
        'mobile_update_required_text' => 'update_required_text',
        'mobile_update_required_checking' => 'update_required_checking',
        'mobile_update_required_store_button' => 'update_required_store_button',
        'mobile_update_required_try_again_button' => 'update_required_try_again_button',
        'mobile_update_available_title' => 'update_available_title',
        'mobile_update_available_text' => 'update_available_text',
        'mobile_update_available_store_button' => 'update_available_store_button',
        'mobile_update_available_dismiss_button' => 'update_available_dismiss_button',
    ];

    /** Fields stored as textarea (the two body messages); the rest are text. */
    public const TEXTAREA_FIELDS = [
        'mobile_update_required_text',
        'mobile_update_available_text',
    ];

    /**
     * @var array<string, array{title: string, help: string}>
     */
    public const FIELD_METADATA = [
        'mobile_update_required_title' => [
            'title' => 'Update required: Title',
            'help' => 'Title of the blocking update screen when the installed app is below the minimum.',
        ],
        'mobile_update_required_text' => [
            'title' => 'Update required: Message',
            'help' => 'Body text of the blocking update screen.',
        ],
        'mobile_update_required_checking' => [
            'title' => 'Update required: Checking',
            'help' => 'Status line shown while the app checks for an update.',
        ],
        'mobile_update_required_store_button' => [
            'title' => 'Update required: Store button',
            'help' => 'Label of the button that opens the app store.',
        ],
        'mobile_update_required_try_again_button' => [
            'title' => 'Update required: Try again button',
            'help' => 'Label of the button that retries the version check.',
        ],
        'mobile_update_available_title' => [
            'title' => 'Update available: Title',
            'help' => 'Title of the non-blocking update hint when a newer release is recommended.',
        ],
        'mobile_update_available_text' => [
            'title' => 'Update available: Message',
            'help' => 'Body text of the non-blocking update hint.',
        ],
        'mobile_update_available_store_button' => [
            'title' => 'Update available: Store button',
            'help' => 'Label of the button that opens the app store from the hint.',
        ],
        'mobile_update_available_dismiss_button' => [
            'title' => 'Update available: Dismiss button',
            'help' => 'Label of the button that dismisses the hint for this session.',
        ],
    ];

    /** @return list<string> */
    public static function fieldNames(): array
    {
        return array_keys(self::FIELD_KEYS);
    }

    /** @return array<string, string> */
    public static function defaults(): array
    {
        return self::TEXTS;
    }
}
