<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Entity\Asset;
use App\Service\CMS\AssetTexts;
use App\Repository\AssetRepository;
use App\Service\CMS\Admin\AssetStorageService;
use App\Service\CMS\Common\StyleNames;
use App\Service\Core\BaseService;
use App\Service\Core\UserContextAwareService;
use App\Service\System\PlatformAboutService;

/**
 * Adds to a page payload what is read at serve time and never stored in the page cache: the `about` block of
 * the `version` style (it depends on the caller) and the default alt of an asset (it belongs to the asset, so
 * an alt edit reaches a cached page at once).
 */
class PageServeTimeAdditions extends BaseService
{
    public function __construct(
        private readonly PlatformAboutService $platformAbout,
        private readonly UserContextAwareService $userContextAwareService,
        private readonly AssetRepository $assetRepository,
        private readonly AssetStorageService $assetStorage,
        private readonly AssetTexts $assetTexts,
    ) {
    }

    /**
     * Add the `about` block to every `version` section of the page payload.
     *
     * It belongs to the caller, not to the page: guests and users without
     * `admin.system.read` get no versions, so it is built here, per request,
     * after the page cache, and never stored in the cached payload (anonymous
     * visitors share one cache entry). Pages without a `version` section cost
     * one walk of the section tree and nothing else.
     *
     * @param array<string, mixed> $pageData
     * @return array<string, mixed>
     */
    public function withPlatformAboutOnPage(array $pageData): array
    {
        $page = $pageData['page'] ?? null;
        if (!is_array($page) || !is_array($page['sections'] ?? null)) {
            return $pageData;
        }

        if (!$this->containsStyle($page['sections'], StyleNames::STYLE_VERSION)) {
            return $pageData;
        }

        $about = $this->platformAbout->aboutForCaller($this->userContextAwareService->getCurrentUser());
        $page['sections'] = $this->fillPlatformAbout($page['sections'], $about);
        $pageData['page'] = $page;

        return $pageData;
    }

    /**
     * @param array<array-key, mixed> $sections
     */
    private function containsStyle(array $sections, string $styleName): bool
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            if (($section['style_name'] ?? null) === $styleName) {
                return true;
            }
            if (is_array($section['children'] ?? null) && $this->containsStyle($section['children'], $styleName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $sections
     * @param array<string, mixed> $about
     * @return list<array<string, mixed>>
     */
    private function fillPlatformAbout(array $sections, array $about): array
    {
        $filled = [];
        foreach ($sections as $section) {
            $section = $this->asAssocArray($section);
            if (($section['style_name'] ?? null) === StyleNames::STYLE_VERSION) {
                $section['about'] = $about;
            }
            if (is_array($section['children'] ?? null)) {
                $section['children'] = $this->fillPlatformAbout($section['children'], $about);
            }
            $filled[] = $section;
        }

        return $filled;
    }

    /**
     * {@see withAssetDefaultAlts()} for the sections of a whole page payload.
     *
     * @param array<string, mixed> $pageData
     * @param list<int> $chain the language chain of the request
     * @return array<string, mixed>
     */
    public function withAssetDefaultAltsOnPage(array $pageData, array $chain): array
    {
        $page = $pageData['page'] ?? null;
        if (!is_array($page) || !is_array($page['sections'] ?? null)) {
            return $pageData;
        }

        $page['sections'] = $this->withAssetDefaultAlts(array_values(array_map(
            fn (mixed $section): array => $this->asAssocArray($section),
            $page['sections']
        )), $chain);
        $pageData['page'] = $page;

        return $pageData;
    }

    /**
     * Fill an empty section `alt` from the default alt of the asset in its
     * `img_src`. A section's own alt always wins; the asset alt is only the
     * fallback, so an image is described once at upload and reused everywhere.
     * One batched lookup for the whole page.
     *
     * @param list<array<string, mixed>> $sections
     * @param list<int> $chain the language chain of the request: the asset alt is a text of the store
     * @return list<array<string, mixed>>
     */
    public function withAssetDefaultAlts(array $sections, array $chain): array
    {
        $keys = [];
        $this->collectAltlessImageKeys($sections, $keys);
        if ($keys === []) {
            return $sections;
        }

        $assets = $this->assetRepository->findByUuids(array_values($keys));
        $altById = $this->assetTexts->alts(array_values(array_map(static fn (Asset $asset): int => (int) $asset->getId(), $assets)), $chain);
        $alts = [];
        foreach ($assets as $key => $asset) {
            $alt = $altById[(int) $asset->getId()] ?? null;
            if ($alt !== null) {
                $alts[$key] = $alt;
            }
        }

        return $alts === [] ? $sections : $this->fillAltlessImages($sections, $alts);
    }

    /**
     * @param array<array-key, mixed> $sections
     * @param array<string, string> $keys collected asset lookup keys
     */
    private function collectAltlessImageKeys(array $sections, array &$keys): void
    {
        foreach ($sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $key = $this->altlessImageKey($section);
            if ($key !== null) {
                $keys[$key] = $key;
            }
            if (is_array($section['children'] ?? null)) {
                $this->collectAltlessImageKeys($section['children'], $keys);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @param array<string, string> $alts asset lookup key => default alt
     * @return list<array<string, mixed>>
     */
    private function fillAltlessImages(array $sections, array $alts): array
    {
        $filled = [];
        foreach ($sections as $section) {
            $key = $this->altlessImageKey($section);
            if ($key !== null && isset($alts[$key])) {
                $section['alt'] = ['content' => $alts[$key]];
            }
            if (is_array($section['children'] ?? null)) {
                $section['children'] = $this->fillAltlessImages(
                    array_values(array_map(fn (mixed $child): array => $this->asAssocArray($child), $section['children'])),
                    $alts
                );
            }
            $filled[] = $section;
        }

        return $filled;
    }

    /**
     * The asset lookup key of a section's `img_src` when its alt is empty, or
     * null when there is nothing to fill.
     *
     * @param array<array-key, mixed> $section
     */
    private function altlessImageKey(array $section): ?string
    {
        $src = is_array($section['img_src'] ?? null) ? ($section['img_src']['content'] ?? null) : null;
        if (!is_string($src) || $src === '') {
            return null;
        }

        $alt = is_array($section['alt'] ?? null) ? ($section['alt']['content'] ?? null) : null;
        if (is_string($alt) && trim($alt) !== '') {
            return null;
        }

        return $this->assetStorage->uuidFromReference($src);
    }
}
