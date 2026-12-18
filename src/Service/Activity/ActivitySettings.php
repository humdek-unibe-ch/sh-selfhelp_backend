<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

/**
 * The eight properties of the settings page `tpfwb-activity-tracking` (D321).
 */
final readonly class ActivitySettings
{
    public const PAGE_KEYWORD = 'tpfwb-activity-tracking';

    public const ENABLED = 'activity_enabled';
    public const TRACK_PAGE_TIME = 'activity_track_page_time';
    public const TRACK_CLICKS = 'activity_track_clicks';
    public const AUDIENCE = 'activity_audience';
    public const PERSONAL_CHOICE = 'activity_personal_choice';
    public const PAGES_MODE = 'activity_pages_mode';
    public const PAGES = 'activity_pages';
    public const RETENTION_DAYS = 'activity_retention_days';

    public const AUDIENCE_ALL_USERS = 'all_users';
    public const AUDIENCE_TRACKED_GROUPS = 'tracked_groups';

    public const CHOICE_NONE = 'none';
    public const CHOICE_OPT_IN = 'opt_in';
    public const CHOICE_OPT_OUT = 'opt_out';

    public const PAGES_ALL_EXCEPT = 'all_except';
    public const PAGES_ONLY_SELECTED = 'only_selected';

    /** @var list<string> */
    public const NAMES = [
        self::ENABLED,
        self::TRACK_PAGE_TIME,
        self::TRACK_CLICKS,
        self::AUDIENCE,
        self::PERSONAL_CHOICE,
        self::PAGES_MODE,
        self::PAGES,
        self::RETENTION_DAYS,
    ];

    /**
     * @param list<int> $pages
     */
    public function __construct(
        public bool $enabled,
        public bool $trackPageTime,
        public bool $trackClicks,
        public string $audience,
        public string $personalChoice,
        public string $pagesMode,
        public array $pages,
        public int $retentionDays,
    ) {
    }

    public static function defaults(): self
    {
        return new self(
            false,
            true,
            false,
            self::AUDIENCE_ALL_USERS,
            self::CHOICE_OPT_IN,
            self::PAGES_ALL_EXCEPT,
            [],
            365,
        );
    }

    /**
     * Stored property values, field name => content as written on the page.
     *
     * @param array<string, string> $values
     */
    public static function fromStored(array $values): self
    {
        $defaults = self::defaults();
        $pages = self::parsePages($values[self::PAGES] ?? '[]');

        return new self(
            self::isOn($values[self::ENABLED] ?? '0'),
            self::isOn($values[self::TRACK_PAGE_TIME] ?? '1'),
            self::isOn($values[self::TRACK_CLICKS] ?? '0'),
            self::enumOr($values[self::AUDIENCE] ?? $defaults->audience, [self::AUDIENCE_ALL_USERS, self::AUDIENCE_TRACKED_GROUPS], $defaults->audience),
            self::enumOr($values[self::PERSONAL_CHOICE] ?? $defaults->personalChoice, [self::CHOICE_NONE, self::CHOICE_OPT_IN, self::CHOICE_OPT_OUT], $defaults->personalChoice),
            self::enumOr($values[self::PAGES_MODE] ?? $defaults->pagesMode, [self::PAGES_ALL_EXCEPT, self::PAGES_ONLY_SELECTED], $defaults->pagesMode),
            $pages,
            max(0, (int) ($values[self::RETENTION_DAYS] ?? '365')),
        );
    }

    /**
     * @return array{
     *     activity_enabled: bool,
     *     activity_track_page_time: bool,
     *     activity_track_clicks: bool,
     *     activity_audience: string,
     *     activity_personal_choice: string,
     *     activity_pages_mode: string,
     *     activity_pages: list<int>,
     *     activity_retention_days: int
     * }
     */
    public function toArray(): array
    {
        return [
            self::ENABLED => $this->enabled,
            self::TRACK_PAGE_TIME => $this->trackPageTime,
            self::TRACK_CLICKS => $this->trackClicks,
            self::AUDIENCE => $this->audience,
            self::PERSONAL_CHOICE => $this->personalChoice,
            self::PAGES_MODE => $this->pagesMode,
            self::PAGES => $this->pages,
            self::RETENTION_DAYS => $this->retentionDays,
        ];
    }

    public function storedValue(string $field): string
    {
        return match ($field) {
            self::ENABLED => $this->enabled ? '1' : '0',
            self::TRACK_PAGE_TIME => $this->trackPageTime ? '1' : '0',
            self::TRACK_CLICKS => $this->trackClicks ? '1' : '0',
            self::AUDIENCE => $this->audience,
            self::PERSONAL_CHOICE => $this->personalChoice,
            self::PAGES_MODE => $this->pagesMode,
            self::PAGES => json_encode($this->pages, JSON_THROW_ON_ERROR),
            self::RETENTION_DAYS => (string) $this->retentionDays,
            default => throw new \InvalidArgumentException(sprintf('Unknown activity setting "%s".', $field)),
        };
    }

    /**
     * @param array<string, mixed> $changes
     */
    public function withChanges(array $changes): self
    {
        $unknown = array_diff(array_keys($changes), self::NAMES);
        if ($unknown !== []) {
            throw \App\Exception\ServiceException::withText(
                'activity_settings_invalid',
                'Unknown activity setting: ' . implode(', ', $unknown),
            );
        }

        $enabled = array_key_exists(self::ENABLED, $changes) ? self::asBool($changes[self::ENABLED], self::ENABLED) : $this->enabled;
        $pageTime = array_key_exists(self::TRACK_PAGE_TIME, $changes) ? self::asBool($changes[self::TRACK_PAGE_TIME], self::TRACK_PAGE_TIME) : $this->trackPageTime;
        $clicks = array_key_exists(self::TRACK_CLICKS, $changes) ? self::asBool($changes[self::TRACK_CLICKS], self::TRACK_CLICKS) : $this->trackClicks;
        $audience = array_key_exists(self::AUDIENCE, $changes) ? self::asEnum($changes[self::AUDIENCE], self::AUDIENCE, [self::AUDIENCE_ALL_USERS, self::AUDIENCE_TRACKED_GROUPS]) : $this->audience;
        $choice = array_key_exists(self::PERSONAL_CHOICE, $changes) ? self::asEnum($changes[self::PERSONAL_CHOICE], self::PERSONAL_CHOICE, [self::CHOICE_NONE, self::CHOICE_OPT_IN, self::CHOICE_OPT_OUT]) : $this->personalChoice;
        $pagesMode = array_key_exists(self::PAGES_MODE, $changes) ? self::asEnum($changes[self::PAGES_MODE], self::PAGES_MODE, [self::PAGES_ALL_EXCEPT, self::PAGES_ONLY_SELECTED]) : $this->pagesMode;
        $pages = array_key_exists(self::PAGES, $changes) ? self::asPageIds($changes[self::PAGES]) : $this->pages;
        $retention = array_key_exists(self::RETENTION_DAYS, $changes) ? self::asRetention($changes[self::RETENTION_DAYS]) : $this->retentionDays;

        return new self($enabled, $pageTime, $clicks, $audience, $choice, $pagesMode, $pages, $retention);
    }

    public function tracksPage(int $pageId): bool
    {
        $named = in_array($pageId, $this->pages, true);

        return $this->pagesMode === self::PAGES_ONLY_SELECTED ? $named : !$named;
    }

    /**
     * @return list<int>
     */
    public static function parsePages(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return self::asPageIds($decoded);
    }

    public static function isOn(string $value): bool
    {
        return in_array(strtolower($value), ['1', 'true', 'on'], true);
    }

    /**
     * @param list<string> $allowed
     */
    private static function enumOr(string $value, array $allowed, string $fallback): string
    {
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private static function asBool(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === 0 || $value === '1' || $value === '0') {
            return (int) $value === 1;
        }

        throw \App\Exception\ServiceException::withText(
            'activity_settings_invalid',
            sprintf('%s must be a boolean.', $field),
        );
    }

    /**
     * @param list<string> $allowed
     */
    private static function asEnum(mixed $value, string $field, array $allowed): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw \App\Exception\ServiceException::withText(
                'activity_settings_invalid',
                sprintf('%s must be one of: %s.', $field, implode(', ', $allowed)),
            );
        }

        return $value;
    }

    /**
     * @return list<int>
     */
    private static function asPageIds(mixed $value): array
    {
        if (!is_array($value)) {
            throw \App\Exception\ServiceException::withText(
                'activity_settings_invalid',
                'activity_pages must be a list of page ids.',
            );
        }

        $ids = [];
        foreach ($value as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $id = (int) $item;
                if ($id > 0 && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
                continue;
            }

            throw \App\Exception\ServiceException::withText(
                'activity_settings_invalid',
                'activity_pages must be a list of page ids.',
            );
        }

        return $ids;
    }

    private static function asRetention(mixed $value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $days = (int) $value;
            if ($days >= 0) {
                return $days;
            }
        }

        throw \App\Exception\ServiceException::withText(
            'activity_settings_invalid',
            'activity_retention_days must be a whole number of 0 or more.',
        );
    }
}
