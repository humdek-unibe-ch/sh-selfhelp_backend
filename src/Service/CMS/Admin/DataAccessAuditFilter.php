<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

/**
 * The filter of the data-access audit list and statistics, as the admin sent it.
 *
 * The controller reads the query string into this value (rule 1.4b: a service never reads the request);
 * {@see AdminAuditService} validates the dates and clamps the page and page size. Statistics read only the
 * two dates.
 */
final class DataAccessAuditFilter
{
    public function __construct(
        public readonly ?int $userId = null,
        public readonly ?string $resourceType = null,
        public readonly ?string $action = null,
        public readonly ?string $permissionResult = null,
        public readonly ?string $dateFrom = null,
        public readonly ?string $dateTo = null,
        public readonly ?string $httpMethod = null,
        public readonly int $page = 1,
        public readonly int $pageSize = 20,
    ) {
    }
}
