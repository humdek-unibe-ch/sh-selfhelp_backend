<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Translation;

use Symfony\Component\HttpFoundation\Response;

/**
 * The words of a result of the Translations save (contract C5): the status of a unit and the reason of a refusal.
 */
final class TranslationRefusal
{
    public const SAVED = 'saved';
    public const UNCHANGED = 'unchanged';
    public const REFUSED = 'refused';

    public const NO_RIGHT = 'no_right';
    public const NOT_FOUND = 'not_found';
    public const PAGE_LOCKED = 'page_locked';
    public const SOURCE_CHANGED = 'source_changed';
    public const TARGET_CHANGED = 'target_changed';
    public const STALE_VERSION = 'stale_version';
    public const INVALID_VALUE = 'invalid_value';
    public const QUEUED_JOBS_CHOICE_REQUIRED = 'queued_jobs_choice_required';
    public const TAGS_MISMATCH = 'tags_mismatch';
    public const VARIABLES_MISMATCH = 'variables_mismatch';

    /** @var list<string> every reason a unit can be refused with */
    public const REASONS = [
        self::NO_RIGHT,
        self::NOT_FOUND,
        self::PAGE_LOCKED,
        self::SOURCE_CHANGED,
        self::TARGET_CHANGED,
        self::STALE_VERSION,
        self::INVALID_VALUE,
        self::QUEUED_JOBS_CHOICE_REQUIRED,
        self::TAGS_MISMATCH,
        self::VARIABLES_MISMATCH,
    ];

    /** The answers of `queued_jobs` (the same words as the action editor). */
    public const QUEUED_APPLY_TEXT = 'apply_text';
    public const QUEUED_KEEP = 'keep';
    public const QUEUED_CANCEL = 'cancel';

    /** @var list<string> */
    public const QUEUED_CHOICES = [self::QUEUED_APPLY_TEXT, self::QUEUED_KEEP, self::QUEUED_CANCEL];

    /**
     * The reason a unit gets when the domain service of its item refuses the write with this status (no right, not
     * found, invalid); null for any other status, which ends the whole item.
     */
    public static function ofStatus(int $status): ?string
    {
        return match ($status) {
            Response::HTTP_FORBIDDEN => self::NO_RIGHT,
            Response::HTTP_NOT_FOUND => self::NOT_FOUND,
            Response::HTTP_BAD_REQUEST => self::INVALID_VALUE,
            default => null,
        };
    }
}
