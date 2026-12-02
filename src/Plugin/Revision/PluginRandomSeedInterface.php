<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Revision;

/**
 * The seed of a random draw a plugin makes for one participant (contract C14), so that a draw can be repeated from
 * the history and a paper can show how every participant got what they got.
 *
 * The seed is deterministic: the same instance, type, item, participant and attempt always give the same seed, on any
 * request and any machine of the instance; another attempt, participant, item or type gives another one. It cannot be
 * guessed from the inputs, because the instance key is a secret of the installation: a participant who knows their own
 * ids cannot work out the seed of a draw they have not seen. (The key is derived from `APP_SECRET`; an instance
 * restored under a new `APP_SECRET` draws new seeds from then on, while the seeds already stored on revisions stay as
 * they were written.)
 *
 * A plugin passes the seed to the record it writes (`PluginRecordWriterInterface::saveFor()`, `$randomSeed`): the host
 * stores it on the revision header (`random_seed`) and puts it in the data exports (`_random_seed`). The host also
 * hands the seed of attempt 1 to the plugin's page runtime as `section.plugin.seed`, for a section that shows an item,
 * so web and mobile draw the same way as the server.
 */
interface PluginRandomSeedInterface
{
    /**
     * @param string $type a resource type code of a plugin (the shape of `resourceTypes[].code`)
     * @param int $itemId the item the draw belongs to (1 or more)
     * @param int $userId the participant the draw is for (1 or more)
     * @param int $attempt the number of the attempt, starting at 1; a participant who repeats the item gets a new draw
     * @return string 64 lower-case hexadecimal characters
     *
     * @throws \InvalidArgumentException a malformed type, an item, user or attempt below 1
     */
    public function seedFor(string $type, int $itemId, int $userId, int $attempt = 1): string;
}
