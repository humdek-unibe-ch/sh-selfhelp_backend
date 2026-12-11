<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Integration\Bundle;

use App\Service\CMS\Admin\BundleEnvelope;
use App\Service\Core\LookupService;
use App\Tests\Support\QaWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Every example bundle the gallery ships (`sh-selfhelp_frontend/examples/pages`, `sections`, `cms-in-cms`, `navigation`)
 * imports on a fresh install and exports back to the same `texts` maps (P2-A5).
 *
 * One case per file. The file is imported through the real route of its kind (page bundle, section bundle onto a
 * page, navigation bundle with the pages it carries), then the same things are exported again and every `texts` map
 * of the export is compared with the maps of the file: a map is `text key => locale => text` of one owner (a page, a
 * section, a menu item, the navigation settings). The comparison does not care where a map stands or what its owner is
 * called, so a keyword prefix does not matter; it counts the maps, so one that is lost or written twice is seen.
 *
 * A route prefix moves the links inside the content with the routes they point at (`PageBundleRoutePrefix`), so the
 * prefix is taken off the exported links before the comparison. An empty text is no text (the store keeps none), so
 * both sides leave empty texts out.
 *
 * The examples live in the sibling frontend repository. A checkout without it falls back to the copies this
 * repository carries in `tests/fixtures/examples/` (pages, cms-in-cms and navigation).
 */
#[Group('integration')]
final class ExampleBundleRoundTripTest extends QaWebTestCase
{
    private const KEYWORD_PREFIX = 'qa_rt_';
    private const ROUTE_PREFIX = '/qa-rt';
    private const SECTION_PAGE = 'qa_rt_section_page';

    /**
     * One case per example file, keyed by its place under `examples/`.
     *
     * @return iterable<string, array{string}>
     */
    public static function exampleFiles(): iterable
    {
        $frontend = dirname(__DIR__, 4) . '/sh-selfhelp_frontend/examples';
        $paths = is_dir($frontend) ? self::jsonFilesBelow($frontend) : [];
        if ($paths === []) {
            $paths = self::jsonFilesBelow(dirname(__DIR__, 2) . '/fixtures/examples');
        }

        foreach ($paths as $name => $path) {
            yield $name => [$path];
        }
    }

    #[DataProvider('exampleFiles')]
    public function testAnExampleImportsAndExportsBackToTheSameTexts(string $path): void
    {
        ini_set('memory_limit', '512M');

        $raw = file_get_contents($path);
        self::assertIsString($raw, $path);
        $source = $this->asArray(json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(BundleEnvelope::VERSION, $source['version'] ?? null, $path . ' is a bundle of the current version.');
        $admin = $this->loginAsQaAdmin();

        $exported = match ($source['format'] ?? null) {
            BundleEnvelope::FORMAT_PAGE => $this->throughPages($source, $admin),
            BundleEnvelope::FORMAT_SECTION => $this->throughSections($source, $admin),
            BundleEnvelope::FORMAT_NAVIGATION => $this->throughNavigation($source, $admin),
            default => self::fail($path . ' is no bundle of a known format: ' . json_encode($source['format'] ?? null)),
        };

        $expected = $this->textMaps($source, false);
        $actual = $this->textMaps($exported, true);
        self::assertNotSame([], $expected, $path . ' carries texts: the round trip has something to prove.');
        $lost = array_diff($expected, $actual);
        $added = array_diff($actual, $expected);
        self::assertSame([], array_slice($lost, 0, 3, true), 'Text maps of the file (at the place named) that the export does not return as they were (first three).');
        self::assertSame([], array_slice($added, 0, 3, true), 'Text maps the export returns (at the place named) that the file does not carry (first three).');
        $expectedCounts = array_count_values(array_values($expected));
        $actualCounts = array_count_values(array_values($actual));
        ksort($expectedCounts);
        ksort($actualCounts);
        self::assertSame($expectedCounts, $actualCounts, 'Every text map comes back as often as the file carries it.');
    }

    // -- the three kinds -------------------------------------------------------------------------------------------------

    /**
     * A page bundle (a page example or a CMS app template): import, then export the pages it created.
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function throughPages(array $bundle, string $token): array
    {
        $created = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages/import', [
            'bundle' => $bundle,
            'options' => ['keywordPrefix' => self::KEYWORD_PREFIX, 'routePrefix' => self::ROUTE_PREFIX],
        ], $token), 201);

        $pageIds = [];
        foreach ($this->asList($created['created'] ?? null) as $page) {
            $pageIds[] = $this->asInt($this->asArray($page)['page_id'] ?? null);
        }
        self::assertNotSame([], $pageIds, 'The import creates pages.');

        return $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages/export', ['pageIds' => $pageIds], $token));
    }

    /**
     * A section bundle: import onto a new page, then export the sections of that page.
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function throughSections(array $bundle, string $token): array
    {
        $page = $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/pages', [
            'keyword' => self::SECTION_PAGE,
            'pageAccessTypeCode' => 'web',
            'url' => '/qa-rt-section-page',
        ], $token), 201);
        $pageId = $this->asInt($page['id'] ?? null);

        $this->assertEnvelopeSuccess($this->jsonRequest('POST', sprintf('/cms-api/v1/admin/pages/%d/sections/import', $pageId), ['position' => 0] + $bundle, $token));
        $exported = $this->assertEnvelopeSuccess($this->jsonRequest('GET', sprintf('/cms-api/v1/admin/pages/%d/sections/export', $pageId), null, $token));

        return $this->asArray($exported['sectionsData'] ?? null);
    }

    /**
     * A navigation bundle: import it over the four menus, then export the menus with their settings and their pages.
     *
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function throughNavigation(array $bundle, string $token): array
    {
        $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/navigation/import', [
            'bundle' => $bundle,
            'options' => [
                'keyword_prefix' => self::KEYWORD_PREFIX,
                'route_prefix' => self::ROUTE_PREFIX,
                'menu_policies' => [
                    LookupService::NAVIGATION_MENU_KEY_WEB_HEADER => 'replace',
                    LookupService::NAVIGATION_MENU_KEY_WEB_FOOTER => 'replace',
                    LookupService::NAVIGATION_MENU_KEY_MOBILE_DRAWER => 'replace',
                    LookupService::NAVIGATION_MENU_KEY_MOBILE_BOTTOM_TABS => 'replace',
                ],
            ],
        ], $token));

        return $this->assertEnvelopeSuccess($this->jsonRequest('POST', '/cms-api/v1/admin/navigation/export', [
            'options' => ['include_pages' => true, 'include_settings' => true],
        ], $token));
    }

    // -- the comparison --------------------------------------------------------------------------------------------------

    /**
     * Every non-empty `texts` map of a bundle at any depth: its place in the bundle => the map as canonical JSON.
     *
     * @param array<mixed> $node
     * @return array<string, string>
     */
    private function textMaps(array $node, bool $withoutRoutePrefix, string $place = ''): array
    {
        $maps = [];
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $at = $place === '' ? (string) $key : $place . '.' . $key;
            if ($key === 'texts') {
                $texts = $this->canonical($value, $withoutRoutePrefix);
                if ($texts !== []) {
                    $maps[$at] = (string) json_encode($texts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                }
                continue;
            }
            $maps += $this->textMaps($value, $withoutRoutePrefix, $at);
        }

        return $maps;
    }

    /**
     * A `texts` map with its keys sorted, its empty texts left out and, when asked, the route prefix taken off its links.
     *
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function canonical(array $value, bool $withoutRoutePrefix): array
    {
        $result = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $item = $this->canonical($item, $withoutRoutePrefix);
                if ($item === []) {
                    continue;
                }
            } elseif (is_string($item)) {
                if ($item === '') {
                    continue;
                }
                if ($withoutRoutePrefix && str_starts_with($item, self::ROUTE_PREFIX . '/')) {
                    $item = substr($item, strlen(self::ROUTE_PREFIX));
                }
            }
            $result[$key] = $item;
        }
        ksort($result);

        return $result;
    }

    // -- files -----------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, string> the place under the folder (`pages/hero-home.bundle.json`) => the path, in order
     */
    private static function jsonFilesBelow(string $folder): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'json') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1))] = $file->getPathname();
            }
        }
        ksort($files);

        return $files;
    }
}
