<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Action;

use App\Service\Revision\Kind\ActionRevisionAdapter;
use App\Service\Revision\RevisionJournal;
use App\Util\ActionConfig;

/**
 * The plain-English account of how an action randomizes (contract C9, C17, C19): what a researcher copies into a paper.
 *
 * It names the method, the blocks, how many are drawn, even presentation, the mode, the seed and the algorithm, how many
 * real participants were assigned, how test participants draw apart, every confirmed allocation change with its version
 * and date, and, as limits, what blinding does not hide. It holds the seed, so it is shown only to the roles that may
 * see the arms (C10).
 */
final class ActionRandomizationSummary
{
    /** The label of a version that confirmed a change of the allocation after participants were assigned (C17). */
    public const CHANGE_LABEL_PREFIX = 'Allocation change confirmed';

    public function __construct(
        private readonly ActionRandomizer $randomizer,
        private readonly RevisionJournal $journal,
    ) {
    }

    /**
     * @return string|null null when the version does not randomize
     */
    public function build(ActionSnapshot $snapshot): ?string
    {
        if (!ActionRandomizer::isRandomized($snapshot)) {
            return null;
        }

        $blocks = count(ActionKeyService::blockKeys($snapshot->config));
        $settings = is_array($snapshot->config[ActionConfig::RANDOMIZER] ?? null) ? $snapshot->config[ActionConfig::RANDOMIZER] : [];
        $even = ($settings[ActionConfig::RANDOMIZER_EVEN_PRESENTATION] ?? false) === true;
        $elements = max(1, is_numeric($settings[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] ?? null) ? (int) $settings[ActionConfig::RANDOMIZER_RANDOM_ELEMENTS] : 1);
        $drawn = min($elements, max(1, $blocks));
        $sticky = ActionRandomizer::modeOf($snapshot) === ActionRandomizer::MODE_STICKY;

        $parts = [];
        $parts[] = sprintf(
            'This action randomizes participants to blocks. It has %d block%s; each participant is assigned %d of them by %s.',
            $blocks,
            $blocks === 1 ? '' : 's',
            $drawn,
            $even
                ? 'even presentation: the blocks shown to the fewest real participants so far are the candidates, and a seeded random draw picks among them'
                : 'a seeded random draw',
        );
        $parts[] = sprintf(
            'The draws come from a stored sequence: draw n is computed with HMAC-SHA256 (%s) from the random seed of the action (%s), the name of the sequence and the position n, so running the draws again from the seed gives the same assignments.',
            ActionRandomizer::ALGORITHM,
            $snapshot->randomSeed ?? 'no seed',
        );

        $assigned = $this->randomizer->assignedCount($snapshot->id);
        $parts[] = sprintf(
            '%d real participant%s %s been assigned so far. Test participants draw from their own sequence (%s), never count in the block counts or in even presentation, and never lock the allocation.',
            $assigned,
            $assigned === 1 ? '' : 's',
            $assigned === 1 ? 'has' : 'have',
            ActionRandomizer::SEQUENCE_TEST,
        );
        $parts[] = $sticky
            ? 'Mode: sticky. A participant keeps the blocks of the first draw for every later trigger.'
            : 'Mode: per trigger. Every trigger draws again and the latest draw is kept.';

        $changes = $this->allocationChanges($snapshot->id);
        $parts[] = $changes === []
            ? 'Allocation changes after participants were assigned: none.'
            : 'Allocation changes after participants were assigned: ' . implode('; ', $changes) . '.';

        $parts[] = 'Limits of blinding: differences between the arms in timing, in the number of jobs or in the forms they use stay visible; the current members of a group that an arm adds people to are visible to everyone who may read that group (give blinded roles no read on arm groups, or use neutral group names); randomness inside a plugin is not covered by this seed.';

        return implode(' ', $parts);
    }

    /**
     * The confirmed allocation changes, oldest first, each with its version and date.
     *
     * @return list<string>
     */
    private function allocationChanges(int $actionId): array
    {
        $changes = [];
        foreach ($this->journal->history(ActionRevisionAdapter::KIND, $actionId, 1, 100)['items'] as $item) {
            $label = is_string($item['label'] ?? null) ? $item['label'] : '';
            if (!str_starts_with($label, self::CHANGE_LABEL_PREFIX)) {
                continue;
            }
            $changes[] = sprintf(
                'version %d on %s (%s)',
                is_numeric($item['version'] ?? null) ? (int) $item['version'] : 0,
                is_string($item['created_at'] ?? null) ? $item['created_at'] : 'an unknown date',
                trim(substr($label, strlen(self::CHANGE_LABEL_PREFIX))) !== '' ? trim(trim(substr($label, strlen(self::CHANGE_LABEL_PREFIX))), '()') : 'confirmed',
            );
        }

        return array_reverse($changes);
    }
}
