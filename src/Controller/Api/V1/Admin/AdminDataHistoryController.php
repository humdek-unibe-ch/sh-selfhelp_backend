<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Exception\ServiceException;
use App\Service\CMS\DataColumnAdminService;
use App\Service\CMS\DataTableService;
use App\Service\Core\ApiResponseFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * History of a data table and of one of its columns (journal kinds `data_table` and `data_column`).
 */
class AdminDataHistoryController extends AbstractController
{
    public function __construct(
        private readonly DataTableService $dataTableService,
        private readonly DataColumnAdminService $columnAdmin,
        private readonly ApiResponseFormatter $responseFormatter,
    ) {
    }

    /**
     * The history of a data table: display name, curated name and the deleted marker.
     *
     * @route /admin/data/tables/{tableId}/history
     * @method GET
     */
    public function getTableHistory(int $tableId, Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->dataTableService->getHistory(
                    $tableId,
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                'responses/admin/revision_history',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The history of one column of a data table: field key, display name, value type and the deleted marker.
     *
     * @route /admin/data/tables/{tableId}/columns/{columnId}/history
     * @method GET
     */
    public function getColumnHistory(int $tableId, int $columnId, Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->columnAdmin->getHistory(
                    $tableId,
                    $columnId,
                    max(1, (int) $request->query->get('page', 1)),
                    max(1, (int) $request->query->get('page_size', 20)),
                ),
                'responses/admin/revision_history',
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatException($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }
}
