<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Service\CMS\Admin\ActionBundleService;
use App\Service\CMS\Admin\AdminActionReader;
use App\Service\CMS\Admin\AdminActionService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Security\DeletedListAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminActionController extends AbstractController
{
    use RequestValidatorTrait;

    public function __construct(
        private readonly AdminActionService $adminActionService,
        private readonly AdminActionReader $adminActionReader,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly DeletedListAccess $deletedLists,
        private readonly ActionBundleService $actionBundles,
    ) {
    }

    /**
     * Create action
     * @route /admin/actions
     * @method POST
     */
    public function createAction(Request $request): JsonResponse
    {
        // Validate OUTSIDE the try/catch so a schema RequestValidationException
        // (or an InvalidArgumentException for malformed JSON) propagates to the
        // ApiExceptionListener, which emits the canonical 400 with validation
        // details — the broad catch below would otherwise mis-report it as 500.
        $data = $this->validateRequest($request, 'requests/admin/create_action', $this->jsonSchemaValidationService);

        try {
            $result = $this->adminActionService->createAction($this->toAssocArray($data));

            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/admin/actions/action_envelope',
                Response::HTTP_CREATED
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Export actions as one action bundle (`selfhelp/action-bundle` 3.0): the actions named in `?ids=1,2`, each with its
     * config, its texts and references to the groups, tables and assets it names. The caller must be allowed to read each.
     * @route /admin/actions/export
     * @method GET
     */
    public function exportActions(Request $request): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->actionBundles->export($this->actionBundles->idsOf($request->query->get('ids'))),
                'responses/admin/actions/action_bundle_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Import an action bundle: every action becomes a new action, created as `POST /admin/actions` creates one. All or
     * none: a problem answers 400 (`bundle_format`, `bundle_version`, `bundle_reference`, `bundle_invalid`) with every
     * problem listed, and nothing is created.
     * @route /admin/actions/import
     * @method POST
     */
    public function importActions(Request $request): JsonResponse
    {
        // Validated outside the try/catch for the reason given at createAction()
        $data = $this->validateRequest($request, 'requests/admin/import_actions', $this->jsonSchemaValidationService);

        try {
            return $this->responseFormatter->formatSuccess(
                $this->actionBundles->import($this->toAssocArray($data['bundle'] ?? [])),
                'responses/admin/actions/action_import_envelope',
                Response::HTTP_CREATED
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get actions with pagination: the actions the caller may read, `?deleted=only|include` for those who may delete
     * @route /admin/actions
     * @method GET
     */
    public function getActions(Request $request): JsonResponse
    {
        try {
            $page = (int) $request->query->get('page', 1);
            $pageSize = (int) $request->query->get('pageSize', 20);
            $search = $request->query->get('search');
            $sort = $request->query->get('sort');
            $sortDirection = $request->query->get('sortDirection', 'asc');
            $triggerTypeId = $request->query->has('triggerTypeId') ? (int) $request->query->get('triggerTypeId') : null;
            $dataTableId = $request->query->has('dataTableId') ? (int) $request->query->get('dataTableId') : null;

            $result = $this->adminActionReader->getActions(
                $page,
                $pageSize,
                is_string($search) ? $search : null,
                is_string($sort) ? $sort : null,
                $sortDirection === 'desc' ? 'desc' : 'asc',
                $triggerTypeId,
                $dataTableId,
                $this->deletedLists->filterFor($request->query->get('deleted'), 'admin.action.delete'),
            );

            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/admin/actions/actions_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The job types that enabled plugins offer to actions (C12): type, plugin id, label,
     * the flat config schema of the job's `plugin_config` and its resource fields.
     * @route /admin/actions/plugin-job-types
     * @method GET
     */
    public function getPluginJobTypes(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminActionReader->getPluginJobTypes(),
                'responses/admin/actions/plugin_job_types',
                Response::HTTP_OK,
                false,
                // The list holds plain arrays and objects only; normalizing would turn an empty `{}` into `[]`.
                true
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Update action. An action with queued jobs answers 409 until the body says what happens to them (`queued_jobs`);
     * a randomized action with assigned participants answers 409 until `randomization_change: "confirm"` is sent.
     * @route /admin/actions/{actionId}
     * @method PUT
     */
    public function updateAction(Request $request, int $actionId): JsonResponse
    {
        // Validate OUTSIDE the try/catch (see createAction) so validation/JSON
        // errors surface as a 400 through the ApiExceptionListener instead of
        // being collapsed into a 500 by the broad catch below.
        $data = $this->validateRequest($request, 'requests/admin/update_action', $this->jsonSchemaValidationService);

        try {
            $result = $this->adminActionService->updateAction($actionId, $this->toAssocArray($data));

            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/admin/actions/action_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Delete action: marks it deleted (nothing is removed); an action with queued jobs asks what to do with them
     * @route /admin/actions/{actionId}
     * @method DELETE
     */
    public function deleteAction(Request $request, int $actionId): JsonResponse
    {
        $body = $this->optionalBody($request, 'requests/admin/delete_action');

        try {
            $queuedJobs = $body['queued_jobs'] ?? $request->query->get('queued_jobs');
            $this->adminActionService->deleteAction($actionId, is_string($queuedJobs) ? $queuedJobs : null);

            return $this->responseFormatter->formatSuccess(['deleted' => true], 'responses/admin/actions/action_deleted_envelope');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Bring an action marked deleted back
     * @route /admin/actions/{actionId}/restore
     * @method POST
     */
    public function restoreAction(int $actionId): JsonResponse
    {
        try {
            $this->adminActionService->restoreAction($actionId);

            return $this->responseFormatter->formatSuccess(['restored' => true], 'responses/admin/restored');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Get single action by ID
     * @route /admin/actions/{actionId}
     * @method GET
     */
    public function getActionById(int $actionId): JsonResponse
    {
        try {
            $result = $this->adminActionReader->getActionById($actionId);
            return $this->responseFormatter->formatSuccess(
                $result,
                'responses/admin/actions/action_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Pause an action: it plans nothing and its queued jobs wait
     * @route /admin/actions/{actionId}/pause
     * @method POST
     */
    public function pauseAction(int $actionId): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminActionService->pauseAction($actionId),
                'responses/admin/actions/action_state_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * Resume a paused action; queued jobs that became due meanwhile need `overdue: "send" | "skip"` (409 until given)
     * @route /admin/actions/{actionId}/resume
     * @method POST
     */
    public function resumeAction(Request $request, int $actionId): JsonResponse
    {
        $body = $this->optionalBody($request, 'requests/admin/resume_action');

        try {
            $overdue = $body['overdue'] ?? null;

            return $this->responseFormatter->formatSuccess(
                $this->adminActionService->resumeAction($actionId, is_string($overdue) ? $overdue : null),
                'responses/admin/actions/action_state_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * What the current version of the action would do for a user and/or a record version; writes nothing
     * @route /admin/actions/{actionId}/dry-run
     * @method POST
     */
    public function dryRunAction(Request $request, int $actionId): JsonResponse
    {
        $body = $this->optionalBody($request, 'requests/admin/dry_run_action');

        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminActionReader->dryRunAction(
                    $actionId,
                    $this->asIntOrNullField($body, 'user_id'),
                    $this->asStringOrNullField($body, 'record_ref'),
                ),
                'responses/admin/actions/action_dry_run_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The versions of an action, newest first
     * @route /admin/actions/{actionId}/history
     * @method GET
     */
    public function getActionHistory(Request $request, int $actionId): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminActionReader->getActionHistory(
                    $actionId,
                    max(1, (int) $request->query->get('page', 1)),
                    min(100, max(1, (int) $request->query->get('page_size', 20))),
                ),
                'responses/admin/revision_history'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * What changed between two versions of an action (`?from=&to=`)
     * @route /admin/actions/{actionId}/compare
     * @method GET
     */
    public function compareActionVersions(Request $request, int $actionId): JsonResponse
    {
        try {
            $from = (int) $request->query->get('from', 0);
            $to = (int) $request->query->get('to', 0);
            if ($from < 1 || $to < 1) {
                return $this->responseFormatter->formatError('versions_required', Response::HTTP_BAD_REQUEST, message: 'from and to versions are required');
            }

            return $this->responseFormatter->formatSuccess(
                $this->adminActionReader->compareActionVersions($actionId, $from, $to),
                'responses/admin/actions/action_compare_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The trigger log of an action: what each trigger planned or why it did not
     * @route /admin/actions/{actionId}/trigger-logs
     * @method GET
     */
    public function getActionTriggerLogs(Request $request, int $actionId): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess(
                $this->adminActionReader->getActionTriggerLogs(
                    $actionId,
                    max(1, (int) $request->query->get('page', 1)),
                    min(100, max(1, (int) $request->query->get('page_size', 20))),
                ),
                'responses/admin/actions/action_trigger_logs_envelope'
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * The body of a request whose body is optional: an empty body is `{}`, anything else is validated.
     *
     * @return array<string, mixed>
     */
    private function optionalBody(Request $request, string $schemaName): array
    {
        if (trim($request->getContent()) === '') {
            return [];
        }

        return $this->toAssocArray($this->validateRequest($request, $schemaName, $this->jsonSchemaValidationService));
    }
}
