<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Controller\Api\V1\Admin;

use App\Entity\DataTable;
use App\Controller\Api\V1\Frontend\FormFileController;
use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\CMS\Admin\AdminDataHistoryService;
use App\Service\CMS\Admin\DataBrowserReader;
use App\Service\CMS\Admin\DataQueryPreviewService;
use App\Service\CMS\Admin\DataTableExportService;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataColumnAdminService;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\DataWrite\RecordExclusionService;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\LookupService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataQuery\DataFilterGroup;
use App\Service\CMS\DataQuery\DataFilterJson;
use App\Service\CMS\DataQuery\DataQuery;
use App\Service\CMS\DataQuery\DataQueryException;
use App\Service\CMS\DataQuery\DataQueryLimits;
use App\Service\CMS\DataQuery\DataSort;
use App\Service\Security\DataAccessSecurityService;
use App\Service\Security\DeletedListAccess;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * The admin routes of the data store: tables, columns, records, record history and exports.
 *
 * Every action checks the permission on the table, calls one service and formats the answer; the work
 * sits in {@see DataTableService} (tables), {@see DataColumnAdminService} (columns), {@see DataService}
 * (record writes), {@see RecordExclusionService}, {@see DataBrowserReader}, {@see AdminDataHistoryService}
 * and {@see DataTableExportService}.
 */
class AdminDataController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly DataColumnAdminService $columnAdmin,
        private readonly RecordExclusionService $exclusions,
        private readonly DataBrowserReader $browser,
        private readonly DataQueryPreviewService $dataQueryPreviewService,
        private readonly AdminDataHistoryService $recordHistory,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly UserContextService $userContextService,
        private readonly FormFileUploadService $formFileUploadService,
        private readonly DataTableExportService $exports,
        private readonly DeletedListAccess $deletedLists,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Preview how an entry-style filter will be read by the data query engine
     * (structured filter, sort and page window). Nothing is executed.
     */
    public function queryPreview(Request $request): JsonResponse
    {
        try {
            $payload = $this->validateRequest($request, 'requests/admin/data_query_preview', $this->jsonSchemaValidationService);

            $preview = $this->prepareQueryPreviewResponse($this->dataQueryPreviewService->preview($this->toAssocArray($payload)));
            $this->jsonSchemaValidationService->validate($preview, 'responses/admin/data_query_preview');

            return $this->responseFormatter->formatSuccess($preview, null, Response::HTTP_OK, false, true);
        } catch (RequestValidationException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get all data tables
     * Filtered by table access permissions with caching
     */
    public function getDataTables(Request $request): JsonResponse
    {
        try {
            $userId = $this->requireUserId();

            // Tables marked deleted are listed only on request, and only to callers with the delete right (C3).
            $dataTables = $this->browser->tables(
                $userId,
                $this->deletedLists->filterFor($request->query->get('deleted'), 'admin.data.delete')
            );

            return $this->responseFormatter->formatSuccess(['dataTables' => $dataTables]);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get data rows from a data table
     * Filtered by table access permissions
     * Query keys of 3h.2: page (default 1), page_size (default 25, 1 to 100), sort (default record_id),
     * direction (default desc), filter (URL-encoded JSON group, optional), plus today's table_name, user_id,
     * exclude_deleted, language_id, include_test, include_excluded.
     */
    public function getData(Request $request): JsonResponse
    {
        try {
            $tableName = (string) $request->query->get('table_name', '');
            if ($tableName === '') {
                return $this->responseFormatter->formatError('invalid_table_name', Response::HTTP_BAD_REQUEST, message: 'Missing or invalid table_name');
            }

            $dataTable = $this->requireTable($tableName);
            $currentUserId = $this->requireUserId();
            // Check if user has permission to access this data table
            $this->requireAccess($currentUserId, (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ);

            $userId = $request->query->has('user_id') ? (int) $request->query->get('user_id') : null;
            $excludeDeleted = filter_var($request->query->get('exclude_deleted', 'true'), FILTER_VALIDATE_BOOLEAN);
            $languageId = $request->query->has('language_id') ? (int) $request->query->get('language_id') : DataQuery::NO_LANGUAGE;

            $page = $request->query->has('page') ? (int) $request->query->get('page') : 1;
            $pageSize = $request->query->has('page_size') ? (int) $request->query->get('page_size') : DataQueryLimits::DEFAULT_PAGE_SIZE;
            $sort = $request->query->has('sort') ? (string) $request->query->get('sort') : 'record_id';
            $direction = $request->query->has('direction') ? strtolower((string) $request->query->get('direction')) : DataSort::DESC;
            if ($page < 1 || $pageSize < 1 || $pageSize > DataQueryLimits::MAX_PAGE_SIZE || $sort === '' || !in_array($direction, [DataSort::ASC, DataSort::DESC], true)) {
                return $this->responseFormatter->formatError('request_invalid', Response::HTTP_BAD_REQUEST, message: 'The data grid query is not valid');
            }

            $filter = null;
            if ($request->query->has('filter')) {
                $rawFilter = $request->query->get('filter');
                $decoded = is_string($rawFilter) ? json_decode($rawFilter, true) : $rawFilter;
                if (!is_array($decoded)) {
                    throw ServiceException::withText('data_config_filter_invalid', 'The filter is not a valid group.', Response::HTTP_BAD_REQUEST);
                }
                try {
                    $filter = DataFilterJson::parse($decoded);
                } catch (DataQueryException) {
                    throw ServiceException::withText('data_config_filter_invalid', 'The filter is not a valid group.', Response::HTTP_BAD_REQUEST);
                }
            }

            $search = null;
            if ($request->query->has('q')) {
                $term = trim((string) $request->query->get('q'));
                if ($term !== '') {
                    $length = mb_strlen($term);
                    if ($length < DataQueryLimits::SEARCH_MIN_LENGTH || $length > DataQueryLimits::SEARCH_MAX_LENGTH) {
                        throw ServiceException::withText('request_invalid', 'A search has 2 to 100 characters.', Response::HTTP_BAD_REQUEST);
                    }
                    $search = $term;
                }
            }

            // The data browser is an analysis read: records of test users (`include_test=1`) and excluded records
            // (`include_excluded=1`) are left out unless asked for, and every row carries the marks (C11, C12).
            $analysis = AnalysisScope::fromFlags($request->query->get('include_test'), $request->query->get('include_excluded'));

            $payload = $this->browser->read(
                $dataTable,
                $currentUserId,
                $userId,
                $excludeDeleted,
                $languageId,
                $analysis,
                $page,
                $pageSize,
                $sort,
                $direction,
                $filter,
                $search,
            );
            $this->jsonSchemaValidationService->validate($payload, 'responses/admin/data/rows');

            return $this->responseFormatter->formatSuccess($payload);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_fetch_data', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to fetch data');
        }
    }

    /**
     * Delete a single record from any data table (soft-delete via trigger type)
     * Checks if user has DELETE permission for the data table
     */
    public function deleteRecord(Request $request, int $recordId): JsonResponse
    {
        try {
            $tableName = $request->query->get('table_name');
            if (!$tableName) {
                return $this->responseFormatter->formatError('table_name_required', Response::HTTP_BAD_REQUEST, message: 'table_name parameter is required');
            }

            $dataTable = $this->requireTable($tableName);
            // Check if user has DELETE permission for this data table
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_DELETE);

            $ownEntriesOnly = filter_var($request->query->get('own_entries_only', 'true'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $ownEntriesOnly = $ownEntriesOnly === null ? true : $ownEntriesOnly;

            // F127: the record must belong to the table the caller was authorized for.
            $success = $this->dataService->deleteData(
                (int) $dataTable->getId(),
                $recordId,
                $ownEntriesOnly,
                new RecordWriteContext(LookupService::DATA_REVISION_SOURCES_ADMIN)
            );
            return $this->responseFormatter->formatSuccess(['deleted' => $success]);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_delete_record', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to delete record');
        }
    }

    /**
     * Bring a data table marked deleted back, with its records and columns
     * Needs the DELETE permission on the data table; 409 `name_taken` when a live table holds the name
     *
     * @route /admin/data/tables/{tableId}/restore
     * @method POST
     */
    public function restoreDataTable(int $tableId): JsonResponse
    {
        try {
            $this->requireAccess($this->requireUserId(), $tableId, DataAccessSecurityService::PERMISSION_DELETE);

            $this->dataTableService->restoreDataTable($tableId);

            return $this->responseFormatter->formatSuccess(['restored' => true], 'responses/admin/restored');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_restore_data_table', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to restore data table');
        }
    }

    /**
     * Erase the content of a data table for good: its records, their history, the files and the jobs of those records
     * Body: { "confirm_name": "<the table's display name>" } (its name when it has no display name)
     * Needs `admin.data.delete` and the DELETE permission on the table; the table row stays, marked deleted
     *
     * @route /admin/data/tables/{tableId}/erase
     * @method POST
     */
    public function eraseDataTable(Request $request, int $tableId): JsonResponse
    {
        try {
            $this->requireAccess($this->requireUserId(), $tableId, DataAccessSecurityService::PERMISSION_DELETE);

            $data = $this->validateRequest($request, 'requests/admin/erase_data_table', $this->jsonSchemaValidationService);
            $confirmName = is_string($data['confirm_name'] ?? null) ? $data['confirm_name'] : '';

            return $this->responseFormatter->formatSuccess(
                $this->dataTableService->eraseDataTable($tableId, $confirmName),
                'responses/admin/data/table_erased'
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (RequestValidationException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_erase_data_table', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to erase data table');
        }
    }

    /**
     * Bring a column marked deleted back, with its cells
     * Needs the UPDATE permission on the data table; 409 `name_taken` when a live column holds the key
     *
     * @route /admin/data/tables/{tableId}/columns/{columnId}/restore
     * @method POST
     */
    public function restoreColumn(int $tableId, int $columnId): JsonResponse
    {
        try {
            $this->requireAccess($this->requireUserId(), $tableId, DataAccessSecurityService::PERMISSION_UPDATE);

            $this->columnAdmin->restoreColumn($tableId, $columnId);

            return $this->responseFormatter->formatSuccess(['restored' => true], 'responses/admin/restored');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_restore_column', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to restore column');
        }
    }

    /**
     * Mark a record as excluded from analysis (contract C12). The record stays visible to its owner and on pages; the
     * data browser and the exports leave it out unless asked for it. Needs the UPDATE permission on the table.
     * Body: { "reason": "..." } (required). Writes a record revision (operation `exclude`).
     *
     * @route /admin/data/tables/{tableId}/records/{recordId}/exclude
     * @method POST
     */
    public function recordExclude(Request $request, int $tableId, int $recordId): JsonResponse
    {
        return $this->markRecord($request, $tableId, $recordId, true);
    }

    /**
     * Include a record in analysis again (contract C12); the reverse of {@see recordExclude()}. Body: { "reason": "..." }
     * (optional note). Writes a record revision (operation `include`).
     *
     * @route /admin/data/tables/{tableId}/records/{recordId}/include
     * @method POST
     */
    public function recordInclude(Request $request, int $tableId, int $recordId): JsonResponse
    {
        return $this->markRecord($request, $tableId, $recordId, false);
    }

    private function markRecord(Request $request, int $tableId, int $recordId, bool $exclude): JsonResponse
    {
        try {
            $this->requireAccess($this->requireUserId(), $tableId, DataAccessSecurityService::PERMISSION_UPDATE);

            // An inclusion may come without a body; an exclusion always names its reason.
            $body = ($exclude || trim($request->getContent()) !== '')
                ? $this->validateRequest(
                    $request,
                    $exclude ? 'requests/admin/exclude_data_record' : 'requests/admin/include_data_record',
                    $this->jsonSchemaValidationService,
                )
                : [];
            $reason = isset($body['reason']) && is_string($body['reason']) ? trim($body['reason']) : null;
            if ($exclude && ($reason === null || $reason === '')) {
                return $this->responseFormatter->formatError('reason_required', Response::HTTP_BAD_REQUEST, message: 'A reason is required to exclude a record');
            }
            if ($reason === '') {
                $reason = null;
            }

            $result = $this->exclusions->setRecordExcluded($tableId, $recordId, $exclude, $reason);

            return $this->responseFormatter->formatSuccess(
                ['table_id' => $tableId, 'record_id' => $recordId] + $result,
                'responses/admin/data/record_exclusion'
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (RequestValidationException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\InvalidArgumentException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError(
                $exclude ? 'record_exclusion_failed' : 'record_inclusion_failed',
                Response::HTTP_INTERNAL_SERVER_ERROR,
                message: $exclude ? 'Failed to exclude record' : 'Failed to include record',
            );
        }
    }

    /**
     * Delete a data table: it is marked deleted, nothing is removed (restore brings it back)
     * Checks if user has DELETE permission for the data table
     */
    public function deleteDataTable(string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Check if user has DELETE permission for this data table
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_DELETE);

            $deleted = $this->dataTableService->deleteDataTable($tableName);
            if (!$deleted) {
                return $this->responseFormatter->formatError('data_table_not_found', Response::HTTP_NOT_FOUND, message: 'Data table not found');
            }
            return $this->responseFormatter->formatSuccess(['deleted' => true]);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_delete_data_table', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to delete data table');
        }
    }

    /**
     * Delete selected columns from a data table
     * Expects JSON body: { "columns": ["colA", "colB", ...] }
     * Filtered by data table access permissions
     */
    public function deleteColumns(Request $request, string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Check if user has permission to update this data table (since we're modifying structure)
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

            $data = $this->validateRequest($request, 'requests/admin/delete_data_columns', $this->jsonSchemaValidationService);
            $columns = $this->toStringList($data['columns'] ?? null);

            $result = $this->columnAdmin->deleteColumns($tableName, $columns);
            if ($result === false) {
                return $this->responseFormatter->formatError('data_table_not_found', Response::HTTP_NOT_FOUND, message: 'Data table not found');
            }
            return $this->responseFormatter->formatSuccess(['deleted_column_count' => $result]);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (RequestValidationException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_delete_columns', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to delete columns');
        }
    }

    /**
     * Get columns for a given data table
     * Filtered by data table access permissions
     * Query: deleted=only|include lists the columns marked deleted too (needs `admin.data.delete_columns`; contract C3)
     */
    public function getColumns(Request $request, string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Check if user has permission to read this data table
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ);

            // Columns marked deleted are listed only on request, and only to callers with the delete right (C3).
            $columns = $this->columnAdmin->getColumns(
                $tableName,
                $this->deletedLists->filterFor($request->query->get('deleted'), 'admin.data.delete_columns')
            );
            if ($columns === false) {
                return $this->responseFormatter->formatError('data_table_not_found', Response::HTTP_NOT_FOUND, message: 'Data table not found');
            }
            return $this->responseFormatter->formatSuccess(['columns' => $columns], 'responses/admin/data_table_columns');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_fetch_columns', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to fetch columns');
        }
    }

    /**
     * Curate a column's human-facing display name (addressed by immutable field key).
     * The storage key never changes; this only updates the mutable label and marks
     * it as manually curated so future submissions never overwrite it.
     * Expects JSON body: { "fieldKey": "mood_score", "displayName": "Daily mood" }
     * Requires UPDATE permission on the data table.
     */
    public function updateColumnDisplayName(Request $request, string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Curating a label changes table structure metadata -> require UPDATE.
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

            $data = $this->validateRequest($request, 'requests/admin/update_data_column_display_name', $this->jsonSchemaValidationService);

            $fieldKey = is_string($data['fieldKey'] ?? null) ? $data['fieldKey'] : '';
            $displayNameRaw = $data['displayName'] ?? null;
            $displayName = is_string($displayNameRaw) ? $displayNameRaw : null;

            $updated = $this->columnAdmin->updateColumnDisplayName($tableName, $fieldKey, $displayName);
            if ($updated === false) {
                return $this->responseFormatter->formatError('data_table_column_not_found', Response::HTTP_NOT_FOUND, message: 'Data table or column not found');
            }

            return $this->responseFormatter->formatSuccess(['updated' => true]);
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_update_column_display_name', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to update column display name');
        }
    }

    /**
     * Curate a data table's human-facing display name from the Data browser.
     * Sets the label and marks it manually locked so the form section's
     * `displayName` field never overwrites it on save; an empty/null value resets
     * it to the auto label derived from the form section (issue #56).
     * Expects JSON body: { "displayName": "Daily mood" | null }
     * Requires UPDATE permission on the data table.
     */
    public function updateDataTableDisplayName(Request $request, string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Renaming the table changes its metadata -> require UPDATE.
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_UPDATE);

            $data = $this->validateRequest($request, 'requests/admin/update_data_table_display_name', $this->jsonSchemaValidationService);

            $displayNameRaw = $data['displayName'] ?? null;
            $displayName = is_string($displayNameRaw) ? $displayNameRaw : null;

            $updated = $this->dataTableService->setDataTableDisplayNameCurated($tableName, $displayName);
            if ($updated === false) {
                return $this->responseFormatter->formatError('data_table_not_found', Response::HTTP_NOT_FOUND, message: 'Data table not found');
            }

            return $this->responseFormatter->formatSuccess(['updated' => true]);
        } catch (RequestValidationException $e) {
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_update_data_table_display', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to update data table display name');
        }
    }

    /**
     * Export a single data table as CSV, JSON or Excel (raw, no envelope).
     * Query params: format=csv|json|xlsx, user_id (optional), language_id (optional, default 1), exclude_deleted (optional, default true)
     */
    public function exportTable(Request $request, string $tableName): Response
    {
        try {
            $dataTable = $this->requireTable($tableName);
            $currentUserId = $this->requireUserId();
            $this->requireAccess($currentUserId, (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ);

            $format = strtolower((string) $request->query->get('format', 'csv'));
            if (!in_array($format, ['csv', 'json', 'xlsx'], true)) {
                return $this->responseFormatter->formatError('invalid_format', Response::HTTP_BAD_REQUEST, message: 'format must be csv, json or xlsx');
            }

            $userId = $request->query->has('user_id') ? (int) $request->query->get('user_id') : null;
            $languageId = $request->query->has('language_id') ? (int) $request->query->get('language_id') : DataQuery::NO_LANGUAGE;
            $excludeDeleted = filter_var($request->query->get('exclude_deleted', 'true'), FILTER_VALIDATE_BOOLEAN);

            // Records of test users (`include_test=1`) and excluded records (`include_excluded=1`) are left out
            // unless asked for; the export carries the marks as columns (C11, C12).
            $analysis = AnalysisScope::fromFlags($request->query->get('include_test'), $request->query->get('include_excluded'));
            $file = $this->exports->file($dataTable, $format, $currentUserId, $userId, $excludeDeleted, $languageId, $analysis, $tableName);

            return new Response(
                $file['content'],
                Response::HTTP_OK,
                [
                    'Content-Type' => $file['contentType'],
                    'Content-Disposition' => 'attachment; filename="' . $file['filename'] . '"',
                ]
            );
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            // Log the cause: the generic answer alone hides it, also in CI (F432).
            $this->logger->error('Data table export failed', ['table' => $tableName, 'exception' => $e]);
            return $this->responseFormatter->formatError('export_failed', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Export failed');
        }
    }

    /**
     * Download the uploaded files of the given records of a form data table as
     * one zip (`record_<id>/<field>/<file>`). Query: record_ids=1,2,3 — the rows
     * the admin currently sees. Route permission admin.data.read + table READ.
     */
    public function downloadTableFiles(Request $request, string $tableName): Response
    {
        try {
            $dataTable = $this->requireTable($tableName);
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ);

            $recordIds = array_values(array_filter(
                array_map('intval', explode(',', (string) $request->query->get('record_ids', ''))),
                static fn (int $id): bool => $id > 0
            ));
            $zipPath = $this->formFileUploadService->zipTableFiles($tableName, $recordIds);
            if ($zipPath === null) {
                return $this->responseFormatter->formatError('no_files_found', Response::HTTP_NOT_FOUND, message: 'No files found for these records');
            }
            $label = $dataTable->getDisplayName() ?? $dataTable->getName() ?? $tableName;

            return FormFileController::zipResponse($zipPath, (preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string) $label) ?? 'table') . '_files.zip');
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('download_failed', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Download failed');
        }
    }

    /**
     * Export multiple data tables as a ZIP archive containing one file per table.
     * Body: { table_names, format, user_id?, language_id?, exclude_deleted?, include_test?, include_excluded? }
     * Returns 403 if the user cannot read any of the requested tables.
     */
    public function exportTables(Request $request): Response
    {
        try {
            $currentUserId = $this->requireUserId();

            $data = $this->validateRequest($request, 'requests/admin/data_export_bulk', $this->jsonSchemaValidationService);

            $tableNames = $this->toStringList($data['table_names'] ?? []);
            $format = strtolower($this->asStringField($data, 'format', 'csv'));
            $userId = isset($data['user_id']) && is_int($data['user_id']) ? $data['user_id'] : null;
            $languageId = isset($data['language_id']) && is_int($data['language_id']) ? $data['language_id'] : DataQuery::NO_LANGUAGE;
            $excludeDeleted = $this->asBoolField($data, 'exclude_deleted', true);
            // Records of test users and excluded records are left out unless asked for (C11, C12).
            $analysis = new AnalysisScope(
                $this->asBoolField($data, 'include_test', false),
                $this->asBoolField($data, 'include_excluded', false),
            );

            return new Response(
                $this->exports->zipOfTables($tableNames, $format, $currentUserId, $userId, $excludeDeleted, $languageId, $analysis),
                Response::HTTP_OK,
                [
                    'Content-Type' => 'application/zip',
                    'Content-Disposition' => 'attachment; filename="data_export.zip"',
                ]
            );
        } catch (RequestValidationException $e) {
            // Let the ApiExceptionListener turn schema-validation failures into a
            // 400 envelope instead of swallowing them as a generic 500 below.
            throw $e;
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            // Log the cause: the generic answer alone hides it, also in CI (F432).
            $this->logger->error('Data tables export failed', ['exception' => $e]);
            return $this->responseFormatter->formatError('export_failed', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Export failed');
        }
    }

    /**
     * Get column names for a given data table
     * Filtered by data table access permissions
     */
    public function getColumnNames(string $tableName): JsonResponse
    {
        try {
            $dataTable = $this->requireTable($tableName);
            // Check if user has permission to read this data table
            $this->requireAccess($this->requireUserId(), (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ);

            $columnNames = $this->columnAdmin->getColumnsNames($tableName);
            if ($columnNames === false) {
                return $this->responseFormatter->formatError('data_table_not_found', Response::HTTP_NOT_FOUND, message: 'Data table not found');
            }
            return $this->responseFormatter->formatSuccess(['columnNames' => $columnNames]);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatError('failed_fetch_column_names', Response::HTTP_INTERNAL_SERVER_ERROR, message: 'Failed to fetch column names');
        }
    }

    /**
     * @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    private function prepareQueryPreviewResponse(array $preview): array
    {
        foreach (['route_params', 'route_requirements'] as $key) {
            $map = is_array($preview[$key] ?? null) ? $preview[$key] : [];
            $preview[$key] = $map === [] ? new \stdClass() : $map;
        }

        return $preview;
    }

    // -- record history (contract 6) ---------------------------------------------------------

    public function recordHistory(Request $request, string $tableName, int $recordId): JsonResponse
    {
        try {
            $userId = $this->requireAdminUserId();
            $page = max(1, (int) $request->query->get('page', 1));
            $pageSize = max(1, (int) $request->query->get('page_size', 20));
            $data = $this->recordHistory->versions($tableName, $recordId, $userId, $page, $pageSize);

            return $this->responseFormatter->formatSuccess($data);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    public function recordVersion(Request $request, string $tableName, int $recordId, int $version): JsonResponse
    {
        try {
            $userId = $this->requireAdminUserId();
            $data = $this->recordHistory->version($tableName, $recordId, $userId, $version);

            return $this->responseFormatter->formatSuccess($data);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    public function recordCompare(Request $request, string $tableName, int $recordId): JsonResponse
    {
        try {
            $userId = $this->requireAdminUserId();
            $from = (int) $request->query->get('from', 0);
            $to = (int) $request->query->get('to', 0);
            if ($from < 1 || $to < 1) {
                return $this->responseFormatter->formatError('versions_required', Response::HTTP_BAD_REQUEST, message: 'from and to versions are required');
            }
            $data = $this->recordHistory->compare($tableName, $recordId, $userId, $from, $to);

            return $this->responseFormatter->formatSuccess($data);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    public function recordRestore(Request $request, string $tableName, int $recordId): JsonResponse
    {
        try {
            $userId = $this->requireAdminUserId();
            $body = [];
            if (str_contains((string) $request->headers->get('Content-Type'), 'json')) {
                try {
                    $body = $request->toArray();
                } catch (\Throwable) {
                    $body = [];
                }
            } else {
                $body = $request->request->all();
            }
            $versionRaw = $body['version'] ?? null;
            $version = is_numeric($versionRaw) ? (int) $versionRaw : 0;
            if ($version < 1) {
                return $this->responseFormatter->formatError('version_required', Response::HTTP_BAD_REQUEST, message: 'version is required');
            }
            $dryRun = ($body['dry_run'] ?? false) === true;
            $expectedRaw = $body['expected_version'] ?? null;
            $expected = is_numeric($expectedRaw) ? (int) $expectedRaw : null;
            $fieldKeys = null;
            if (isset($body['field_keys']) && is_array($body['field_keys'])) {
                $fieldKeys = [];
                foreach ($body['field_keys'] as $key) {
                    if (is_string($key) || is_int($key)) {
                        $fieldKeys[] = (string) $key;
                    }
                }
            }
            $data = $this->recordHistory->restore($tableName, $recordId, $userId, $version, $fieldKeys, $expected, $dryRun);

            return $this->responseFormatter->formatSuccess($data);
        } catch (ServiceException $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    public function recordVersionFile(
        Request $request,
        string $tableName,
        int $recordId,
        int $version,
        string $fieldKey,
    ): Response {
        try {
            $userId = $this->requireAdminUserId();
            $file = $this->recordHistory->file(
                $tableName,
                $recordId,
                $userId,
                $version,
                $fieldKey,
                max(DataQuery::NO_LANGUAGE, (int) $request->query->get('file_language', DataQuery::NO_LANGUAGE)),
                max(0, (int) $request->query->get('index', 0)),
            );
            $response = new BinaryFileResponse($file['absolutePath']);
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file['name']);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");

            return $response;
        } catch (ServiceException $e) {
            return new Response($e->displayText(), $e->getCode() >= 400 ? $e->getCode() : Response::HTTP_NOT_FOUND);
        }
    }

    /** The id of the signed-in user; 401 when nobody is signed in. */
    private function requireUserId(): int
    {
        $userId = $this->userContextService->getCurrentUser()?->getId();
        if ($userId === null) {
            throw ServiceException::withText('user_not_authenticated', 'User not authenticated', Response::HTTP_UNAUTHORIZED);
        }

        return $userId;
    }

    /** The live data table of a name; 404 when there is none. */
    private function requireTable(string $tableName): DataTable
    {
        $dataTable = $this->dataService->getDataTableByName($tableName);
        if (!$dataTable) {
            throw ServiceException::withText('data_table_not_found', 'Data table not found', Response::HTTP_NOT_FOUND);
        }

        return $dataTable;
    }

    /** Passes when the user holds the permission on the table; 403 otherwise. */
    private function requireAccess(int $userId, int $tableId, int $permission): void
    {
        if (!$this->dataTableService->canAccessDataTable($userId, $tableId, $permission)) {
            throw ServiceException::withText('access_denied', 'Access denied', Response::HTTP_FORBIDDEN);
        }
    }

    private function requireAdminUserId(): int
    {
        $user = $this->userContextService->getCurrentUser();
        if ($user === null) {
            throw ServiceException::withText('authentication_required', 'Authentication required', Response::HTTP_UNAUTHORIZED);
        }

        return (int) $user->getId();
    }
}


