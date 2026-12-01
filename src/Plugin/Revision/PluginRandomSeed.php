<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Revision;

use App\Plugin\Resource\RegisteredResourceTypes;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@see PluginRandomSeedInterface}: `HMAC-SHA256(key, "<type>|<item>|<user>|<attempt>")`, the key being derived from the
 * secret of the installation with HKDF-SHA256 for this purpose alone, so the raw `APP_SECRET` never signs anything.
 * Nothing here reads a clock, a database or a random source.
 */
final class PluginRandomSeed implements PluginRandomSeedInterface
{
    /** The purpose the key is derived for; changing it changes every seed, so it is part of the algorithm. */
    private const KEY_PURPOSE = 'selfhelp.plugin.random-seed.v1';

    private readonly string $key;

    public function __construct(#[Autowire('%kernel.secret%')] string $appSecret)
    {
        if ($appSecret === '') {
            throw new \LogicException('APP_SECRET is empty; a plugin seed cannot be derived without it.');
        }

        $this->key = hash_hkdf('sha256', $appSecret, 32, self::KEY_PURPOSE);
    }

    public function seedFor(string $type, int $itemId, int $userId, int $attempt = 1): string
    {
        if (preg_match(RegisteredResourceTypes::CODE_PATTERN, $type) !== 1) {
            throw new \InvalidArgumentException(sprintf('"%s" is not the code of a resource type.', $type));
        }
        if ($itemId < 1 || $userId < 1 || $attempt < 1) {
            throw new \InvalidArgumentException('The item, the participant and the attempt of a seed are 1 or more.');
        }

        return hash_hmac('sha256', sprintf('%s|%d|%d|%d', $type, $itemId, $userId, $attempt), $this->key);
    }
}
