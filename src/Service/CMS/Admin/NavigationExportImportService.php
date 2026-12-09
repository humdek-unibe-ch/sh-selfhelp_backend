<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Admin;

use App\Service\Core\BaseService;

/**
 * Entry point of the portable navigation bundle. Export, validation and import live in NavigationBundleExporter, NavigationBundleValidator and NavigationBundleImporter (task 2026-12-08-architecture-cleanup part 9).
 */
class NavigationExportImportService extends BaseService
{
    public const BUNDLE_FORMAT = 'selfhelp/navigation-bundle';
    public const BUNDLE_VERSION = '2.0';
    public const MIN_CORE_VERSION = '0.1.33';

    public const EXPORT_MODE_FULL_SNAPSHOT = 'full_snapshot';
    public const EXPORT_MODE_BRANCH = 'branch';

    public const MISSING_PAGES_STRICT = 'strict';
    public const MISSING_PAGES_SKIP = 'skip_missing';
    public const MISSING_PAGES_STUBS = 'create_stubs';

    public const POLICY_REPLACE = 'replace';
    public const POLICY_MERGE = 'merge';
    public const POLICY_APPEND = 'append';


    public function __construct(
        private readonly NavigationBundleExporter $exporter,
        private readonly NavigationBundleValidator $validator,
        private readonly NavigationBundleImporter $importer,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function exportBundle(array $options = []): array
    {
        return $this->exporter->exportBundle($options);
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     *
     * @return array{valid: bool, issues: list<array{level: string, code: string, message: string, menu_key: ?string}>}
     */
    public function validateImport(array $bundle, array $options = []): array
    {
        return $this->validator->validateImport($bundle, $options);
    }

    /**
     * @param array<string, mixed> $bundle
     * @param array<string, mixed> $options
     *
     * @return array{imported_menus: list<string>, created_items: int, skipped_items: int, imported_pages: list<array{keyword: string, page_id: int}>}
     */
    public function importBundle(array $bundle, array $options = []): array
    {
        return $this->importer->importBundle($bundle, $options);
    }

}
