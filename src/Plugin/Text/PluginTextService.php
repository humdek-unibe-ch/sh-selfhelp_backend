<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Text;

use App\Plugin\Resource\PluginResourceServiceInterface;
use App\Plugin\Resource\RegisteredResourceTypes;
use App\Service\CMS\Translation\TranslationResolver;
use App\Service\Text\RequestLanguage;
use App\Service\Text\TextKey;
use App\Service\Text\TextStore;

/**
 * The host side of {@see PluginTextServiceInterface}: the texts of plugin items in the text store, owner `res:<type>`.
 */
final class PluginTextService implements PluginTextServiceInterface
{
    public function __construct(
        private readonly TextStore $texts,
        private readonly RegisteredResourceTypes $types,
        private readonly PluginResourceServiceInterface $resources,
        private readonly RequestLanguage $language,
        private readonly TranslationResolver $translations,
    ) {
    }

    public function read(string $type, int $id, ?int $languageId = null): array
    {
        $owner = $this->ownerOf($type);
        $chain = $this->translations->chain($this->language->languageId($languageId));

        return $this->texts->resolved($owner, [$id], $chain)[$id] ?? [];
    }

    public function write(string $type, int $id, string $key, int $languageId, ?string $content): void
    {
        $owner = $this->ownerOf($type);
        TextKey::assertValid($key);
        if ($id <= 0) {
            throw new \InvalidArgumentException(sprintf('A plugin item id is positive: %d is none.', $id));
        }

        if ($content === null) {
            $this->texts->delete($owner, $id, $key, $languageId);
        } else {
            $this->texts->write($owner, $id, $key, $languageId, $content);
        }
        $this->resources->changed($type, $id, false);
    }

    public function removeOwner(string $type, int $id): void
    {
        $this->texts->deleteOwner($this->ownerOf($type), $id);
    }

    /**
     * @throws \InvalidArgumentException a type no enabled plugin registers
     */
    private function ownerOf(string $type): string
    {
        $this->types->assertRegistered($type);

        return TextStore::OWNER_RESOURCE_PREFIX . $type;
    }
}
