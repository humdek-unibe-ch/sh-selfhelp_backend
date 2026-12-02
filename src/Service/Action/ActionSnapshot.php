<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionPart;
use App\Service\Versioning\VersionRef;

/**
 * One version of an action, as the journal holds it (contract C5, C16): what the planner plans from.
 *
 * A trigger pins the actions it matched as `action:<id>@v<n>`; the planner reads that exact version (also on every
 * retry), so an edit, a pause or a delete after the event changes nothing in the plan. `version` is 0 only for an
 * action that has no revision yet (the dry run reads the live row then); such a snapshot has no reference.
 */
final readonly class ActionSnapshot
{
    /**
     * @param array<string, mixed> $triggerConfig `group_ids`, `inactive_days`, `time` (C5)
     * @param array<string, mixed> $config blocks, jobs, reminders and the action-wide settings
     * @param array<string, array<int, string>> $translations the text of a job per translation key and language id
     */
    public function __construct(
        public int $id,
        public int $version,
        public string $name,
        public string $trigger,
        public ?int $dataTableId,
        public array $triggerConfig,
        public array $config,
        public bool $paused,
        public array $translations,
        public ?string $randomSeed,
    ) {
    }

    /**
     * @param array<string, RevisionPart> $parts the state of the version (journal `stateAt`, or the adapter's live state)
     */
    public static function fromParts(int $id, int $version, array $parts, ?string $randomSeed): self
    {
        $text = static fn (string $path): string => $parts[RevisionPart::identityOf($path, null)]->value ?? '';
        $tableText = $text(ActionRevisionAdapter::PART_TABLE);

        $translations = [];
        foreach ($parts as $part) {
            if (str_starts_with($part->path, ActionRevisionAdapter::PART_TRANSLATION_PREFIX) && $part->languageId !== null) {
                $translations[substr($part->path, strlen(ActionRevisionAdapter::PART_TRANSLATION_PREFIX))][$part->languageId] = $part->value;
            }
        }

        return new self(
            $id,
            $version,
            $text(ActionRevisionAdapter::PART_NAME),
            $text(ActionRevisionAdapter::PART_TRIGGER),
            $tableText === '' ? null : (int) $tableText,
            self::decodeObject($text(ActionRevisionAdapter::PART_TRIGGER_CONFIG)),
            self::decodeObject($text(ActionRevisionAdapter::PART_CONFIG)),
            $text(ActionRevisionAdapter::PART_PAUSED) === '1',
            $translations,
            $randomSeed,
        );
    }

    /** `action:<id>@v<n>`; null for an action without a revision. */
    public function ref(): ?string
    {
        return $this->version >= 1 ? VersionRef::action($this->id, $this->version) : null;
    }

    /** The text of a translation key in a language; null when there is none. */
    public function text(string $key, int $languageId): ?string
    {
        $content = $this->translations[$key][$languageId] ?? null;

        return is_string($content) && $content !== '' ? $content : null;
    }

    /** @return array<string, mixed> */
    private static function decodeObject(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
