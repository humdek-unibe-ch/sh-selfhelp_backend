<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */


namespace App\Controller\Api\V1\Frontend;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\RequestValidationException;
use App\Exception\ServiceException;
use App\Service\Auth\UserContextService;
use App\Service\Core\PublicId;
use App\Service\CMS\DataRevision\RecordWriteContext;
use App\Service\CMS\DataService;
use App\Service\CMS\Effective\FormInputValidator;
use App\Service\CMS\Effective\FormWriteScope;
use App\Service\CMS\Effective\PageContentRefService;
use App\Service\CMS\FormList\FormListBoundary;
use App\Service\CMS\FormList\FormListGuard;
use App\Service\CMS\FormValidationService;
use App\Service\CMS\FormWrite\FormRequestValues;
use App\Service\CMS\FormWrite\FormWriteFiles;
use App\Service\CMS\OnBehalf\OnBehalfGuard;
use App\Service\Core\ApiResponseFormatter;
use App\Service\Core\LookupService;
use App\Service\JSON\JsonSchemaValidationService;
use App\Service\Push\PushOpenService;
use App\Service\Security\DataAccessSecurityService;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for public form data submissions.
 *
 * Routes are DB-defined (loaded by {@see \App\Routing\ApiRouteLoader}), not PHP
 * attributes — see the `form_submit` / `form_update` / `form_delete` rows in
 * the seeded `api_routes` table (POST/PUT/DELETE /cms-api/v1/forms/*).
 *
 * A form request is untrusted. Every write goes through the same steps, in this order, and
 * a refusal at any step happens before an upload is stored, a row is written or an action is scheduled:
 *
 *  1. the request is read strictly (ids, `expected_version`, `preview`; a multipart request carries text);
 *  2. the write is authorized against the effective page ({@see FormValidationService::authorize()}):
 *     the page is visible, the section is on it, the list it sits in offers the operation;
 *  2b. a request that names `on_behalf_of_user_id` is decided now ({@see OnBehalfGuard}, contract C6): the form must allow
 *     it and the person must manage the participant, else 403 `user_not_managed` (audited) before anything else happens.
 *     From here on "the person's own record" means the participant's, the participant owns what is created and the
 *     uploads are stored under the participant;
 *  3. the payload is checked against the inputs of the effective form ({@see FormInputValidator}): it can set the value
 *     of an input the person may change and nothing else, never the owner or any other row metadata;
 *  4. the record an update or a delete targets is bound to the section's table, to the person (ownership,
 *     table grants) and to the list's dataset; the same checks run again under the record lock;
 *  5. only then are the uploads stored and the record written; an upload whose record was not written is removed.
 *
 * An update or a delete always names the record version the person saw (`expected_version`): a request without
 * it, or with a malformed one, is refused with 400, and a stale one with 409.
 *
 * The strict readers of ids, versions and flags are {@see FormRequestValues}; storing, merging and removing the
 * uploads of a write is {@see FormWriteFiles}.
 */
class FormController extends AbstractController
{
    use RequestValidatorTrait;

    /** Control fields of a multipart request: never a value of the form. */
    private const MULTIPART_CONTROL_KEYS = ['page_id', 'section_id', '__id_sections', 'preview', 'on_behalf_of', 'on_behalf_of_user_id', 'prompt'];

    public function __construct(
        private readonly DataService $dataService,
        private readonly FormValidationService $formValidationService,
        private readonly FormInputValidator $inputValidator,
        private readonly FormListBoundary $listBoundary,
        private readonly ApiResponseFormatter $apiResponseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
        private readonly UserContextService $userContextService,
        private readonly DataAccessSecurityService $dataAccessSecurityService,
        private readonly PageContentRefService $contentRefs,
        private readonly OnBehalfGuard $onBehalfGuard,
        private readonly FormRequestValues $values,
        private readonly FormWriteFiles $files,
        private readonly ClockInterface $clock,
        private readonly PushOpenService $pushOpen,
    ) {}

    /**
     * Submit form data
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function submitForm(Request $request): JsonResponse
    {
        try {
            $isJson = $this->isJsonRequest($request);
            if ($isJson) {
                $requestData = $this->validateRequest($request, 'requests/frontend/submit_form', $this->jsonSchemaValidationService);
                $pageId = $this->asIntField($requestData, 'page_id');
                $sectionId = $this->asIntField($requestData, 'section_id');
                $formData = $this->asArrayField($requestData, 'form_data');
                $preview = ($requestData['preview'] ?? false) === true;
                $onBehalfOf = $this->participantIdOf($requestData);
                $prompt = $this->promptOf($requestData);
            } else {
                $raw = $request->request->all();
                $pageId = $this->values->idOf($raw['page_id'] ?? null);
                $sectionId = $this->values->idOf($raw['section_id'] ?? null);
                $formData = $this->multipartFormData($request);
                $preview = $this->values->flagOf($raw['preview'] ?? null);
                $onBehalfOf = $this->participantIdOf($raw);
                $prompt = $this->promptOf($raw);
            }

            // Determine if user is authenticated
            $currentUser = $this->userContextService->getCurrentUser();
            $isAuthenticated = $currentUser !== null;
            // Anonymous uploads are namespaced under the guest sentinel, never
            // the admin id 1. The saved record's owner is set to NULL by DataService.
            $userId = $currentUser ? (int) $currentUser->getId() : UserContextService::GUEST_USER_ID;

            // The page, the section and the operation, then the payload: nothing is stored before both hold.
            $scope = $this->formValidationService->authorize(FormListGuard::OP_CREATE, $pageId, $sectionId, $preview);
            // A write for a participant is decided before the payload is read: the participant owns the record and its files.
            $participantId = $this->onBehalfGuard->participantOf($onBehalfOf, $scope);
            if ($participantId !== null) {
                $userId = $participantId;
            }
            $formData = $this->values->normalizeFormData($formData, !$isJson);
            $uploads = $this->uploadsOf($request);
            $this->formValidationService->assertPayloadShape($formData, $uploads !== []);
            $accepted = $this->inputValidator->accept($this->formOf($scope), $formData, $uploads, true);

            $stored = [];
            try {
                $data = $this->files->withStoredFiles($accepted['data'], $accepted['files'], $scope, $userId, $sectionId, $stored);

                // The record remembers which version of the page the person was shown (contracts C19 and C15).
                $context = RecordWriteContext::interactive(LookupService::DATA_REVISION_SOURCES_FORM, null)
                    ->forPage($this->contentRefs->forEffective($scope->effective))
                    ->withTrigger(LookupService::ACTION_TRIGGER_TYPES_FINISHED);
                if ($participantId !== null) {
                    $context = $context->withOnBehalfOf($participantId);
                }
                $context = $this->withPrompt($context, $prompt, $currentUser?->getId());

                // Save form data using section ID as table name
                $recordId = $this->dataService->saveData(
                    (string) $sectionId,
                    $data,
                    LookupService::TRANSACTION_BY_BY_USER,
                    null,
                    true,
                    $accepted['labels'],
                    $context,
                );
            } catch (\Throwable $e) {
                $this->files->discardStoredFiles($stored);
                throw $e;
            }

            if ($recordId === false) {
                $this->files->discardStoredFiles($stored);

                return $this->apiResponseFormatter->formatError('save_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.form.save_failed');
            }

            // Prepare response data
            $responseData = [
                'record_id' => $this->publicRecordId($recordId),
                'section_id' => $sectionId,
                'page_id' => $pageId,
                'version' => $this->dataService->getRecordVersion($recordId),
                'submitted_at' => \DateTimeImmutable::createFromInterface($this->clock->now())->format(\DateTimeInterface::ATOM),
                'user_authenticated' => $isAuthenticated
            ];

            return $this->apiResponseFormatter->formatSuccess(
                $responseData,
                'responses/frontend/form_submitted'
            );

        } catch (ServiceException $e) {
            return $this->apiResponseFormatter->formatException($e);
        } catch (RequestValidationException $e) {
            // A body that breaks its request schema is the caller's mistake (400), never a server error: the
            // API exception listener builds the standard answer with the list of errors.
            throw $e;
        } catch (\Exception $e) {
            return $this->apiResponseFormatter->formatThrowable(
                $e,
                is_string($request->attributes->get('_route')) ? $request->attributes->get('_route') : null
            );
        }
    }

    /**
     * Update form data (for authenticated users only)
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function updateForm(Request $request): JsonResponse
    {
        try {
            // Check authentication
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->apiResponseFormatter->formatError('authentication_required', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.authentication_required');
            }

            // Read the request strictly: the version and the target are required, and a malformed value
            // is refused here, before anything else is looked at.
            $isJson = $this->isJsonRequest($request);
            if ($isJson) {
                $requestData = $this->validateRequest($request, 'requests/frontend/update_form', $this->jsonSchemaValidationService);
                $pageId = $this->asIntField($requestData, 'page_id');
                $sectionId = $this->asIntField($requestData, 'section_id');
                $formData = $this->asArrayField($requestData, 'form_data');
                $updateBasedOn = $this->asNullableArrayField($requestData, 'update_based_on');
                $expectedVersion = $this->values->expectedVersionOf($requestData['expected_version'] ?? null);
                $preview = ($requestData['preview'] ?? false) === true;
                $onBehalfOf = $this->participantIdOf($requestData);
                $prompt = $this->promptOf($requestData);
            } else {
                $raw = $request->request->all();
                $pageId = $this->values->idOf($raw['page_id'] ?? null);
                $sectionId = $this->values->idOf($raw['section_id'] ?? null);
                $formData = $this->multipartFormData($request, ['update_based_on', 'expected_version']);
                $prompt = $this->promptOf($raw);
                // The record version the edit was based on (multipart sends it as text): digits only, no coercion.
                $expectedVersion = $this->values->expectedVersionOf($raw['expected_version'] ?? null);
                $preview = $this->values->flagOf($raw['preview'] ?? null);
                $onBehalfOf = $this->participantIdOf($raw);

                $updateBasedOn = null;
                if (array_key_exists('update_based_on', $raw)) {
                    $decoded = is_string($raw['update_based_on']) ? json_decode($raw['update_based_on'], true) : null;
                    if (!is_array($decoded)) {
                        throw ServiceException::keyed('unsupported_target_selection', 'server.form.update_based_on_not_object', Response::HTTP_BAD_REQUEST, ['reason' => 'unsupported_target_selection']);
                    }
                    $updateBasedOn = [];
                    foreach ($decoded as $k => $v) {
                        $updateBasedOn[(string) $k] = $v;
                    }
                }
            }
            if ($updateBasedOn === null || $updateBasedOn === []) {
                // An update changes an entry it names; it never creates one.
                throw ServiceException::keyed('unsupported_target_selection', 'server.form.update_based_on_required', Response::HTTP_BAD_REQUEST, ['reason' => 'unsupported_target_selection']);
            }

            // The page, the section and the operation, then the payload.
            $scope = $this->formValidationService->authorize(FormListGuard::OP_UPDATE, $pageId, $sectionId, $preview);
            // A write for a participant is decided before the payload is read. From here on the participant is the one
            // whose records the person works with: "the person's own record" is the participant's, and only the
            // participant's records can be changed (never the foreign-record path of a shared table).
            $participantId = $this->onBehalfGuard->participantOf($onBehalfOf, $scope);
            $actingOwnerId = $participantId ?? (int) $currentUser->getId();
            $formData = $this->values->normalizeFormData($formData, !$isJson);
            $uploads = $this->uploadsOf($request);
            $this->formValidationService->assertPayloadShape($formData, $uploads !== []);
            $accepted = $this->inputValidator->accept($this->formOf($scope), $formData, $uploads, false);
            $sectionOwnEntriesOnly = $scope->ownEntriesOnly;

            // The dataset of the list the form sits in: the same boundary the list shows, checked again under the lock.
            $listContext = $scope->listSectionId !== null
                ? $this->listBoundary->contextFor($scope->page, $scope->effective, $scope->listSectionId)
                : null;
            if ($listContext !== null && $participantId !== null) {
                // On behalf of a participant the dataset is theirs: their records are the ones the list reaches.
                $listContext = $listContext->forParticipant($participantId);
            }

            // Record edit mode rule (issue #30): when the update explicitly
            // targets a record id, users may always update their OWN record;
            // updating another user's record requires the section to opt out
            // of own_entries_only AND UPDATE permission on the form's data
            // table. The rule lives in canUpdateOwnedRecord so it stays in
            // lockstep with the form-record prefill loader
            // (FormRecordReader::getFormRecordDataForRecord).
            $effectiveOwnEntriesOnly = true;
            if (isset($updateBasedOn['record_id'])) {
                $targetPublicId = $this->values->recordIdOf($updateBasedOn['record_id']);
                $targetRecordId = $this->internalRecordId($targetPublicId);
                $userId = (int) $currentUser->getId();
                $dataTable = $this->dataService->getDataTableByName((string) $sectionId);
                $dataTableId = $dataTable ? (int) $dataTable->getId() : 0;

                // F127: the record must live in THIS section's table. A record of
                // another table, a deleted record and a missing record all get the
                // same answer, so nothing is revealed or touched through a section
                // that is bound to a different table.
                $targetRow = $this->dataService->findRecordInTable($dataTableId, $targetRecordId);
                if ($targetRow === null) {
                    return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
                }

                $recordOwnerId = $targetRow->getIdUsers();
                $isOwnRecord = $recordOwnerId !== null && $recordOwnerId === $actingOwnerId;

                if (!$isOwnRecord) {
                    // own_entries_only never exposes foreign records, so another
                    // owner looks like not found (same as delete and the list boundary).
                    // A write for a participant never reaches a record of somebody else, whatever the section says.
                    if ($sectionOwnEntriesOnly || $participantId !== null) {
                        return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
                    }

                    $hasUpdatePermission = $dataTableId > 0 && $this->dataAccessSecurityService->hasPermission(
                        $userId,
                        'data_table',
                        $dataTableId,
                        DataAccessSecurityService::PERMISSION_UPDATE
                    );

                    // Shared sections defer to the centralized update rule.
                    if (!$this->dataAccessSecurityService->canUpdateOwnedRecord(false, $isOwnRecord, $hasUpdatePermission)) {
                        return $this->apiResponseFormatter->formatError('update_forbidden', Response::HTTP_FORBIDDEN, messageKey: 'server.form.update_forbidden');
                    }

                    // Permission granted: let DataService update the foreign record.
                    $effectiveOwnEntriesOnly = false;
                }

                // Someone who may change the entry still only reaches it through the dataset of the list: a record
                // outside it is as good as missing, for every door of the list.
                if ($listContext !== null && !$this->listBoundary->contains($listContext, $targetRecordId)) {
                    return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
                }
            }

            // The version the person saw is not optional; a save based on an older one stops here, before an
            // upload is stored (the record lock decides again where it cannot be raced).
            $expectedVersion = $this->values->requireVersion($expectedVersion);
            if (isset($targetRecordId)) {
                $this->assertVersionIsCurrent($targetRecordId, $expectedVersion);
            }

            $stored = [];
            try {
                $data = $this->files->withStoredFiles($accepted['data'], $accepted['files'], $scope, $actingOwnerId, $sectionId, $stored);
                $data = $this->files->withFileOps(
                    $data,
                    $accepted['file_ops'],
                    $accepted['files'],
                    $scope,
                    $targetRecordId ?? null,
                );

                $context = RecordWriteContext::interactive(
                    LookupService::DATA_REVISION_SOURCES_FORM,
                    $expectedVersion,
                    $listContext !== null ? $this->listBoundary->guard($listContext) : null,
                )->forPage($this->contentRefs->forEffective($scope->effective))
                    ->withTrigger(LookupService::ACTION_TRIGGER_TYPES_FINISHED);
                if ($participantId !== null) {
                    $context = $context->withOnBehalfOf($participantId);
                }
                $context = $this->withPrompt($context, $prompt, $currentUser->getId());

                // Every explicit Save on a complete core form is a completion event, including a
                // correction through Entry List with Form. The generic writer still defaults an
                // update without a trigger to `updated`; only this boundary pins `finished` on the context.
                // Client-supplied trigger metadata never reaches here (FormInputValidator).

                // The writer still names a record by its internal number; the public id stays on the request.
                $writerTarget = $updateBasedOn;
                if (isset($targetRecordId)) {
                    $writerTarget['record_id'] = $targetRecordId;
                }

                // Update form data
                $recordId = $this->dataService->saveData(
                    (string) $sectionId,
                    $data,
                    LookupService::TRANSACTION_BY_BY_USER,
                    $writerTarget,
                    $effectiveOwnEntriesOnly,
                    $accepted['labels'],
                    $context,
                );
            } catch (\Throwable $e) {
                $this->files->discardStoredFiles($stored);
                throw $e;
            }

            if ($recordId === false) {
                $this->files->discardStoredFiles($stored);

                return $this->apiResponseFormatter->formatError('update_failed', Response::HTTP_INTERNAL_SERVER_ERROR, messageKey: 'server.form.update_failed');
            }

            // Prepare response data
            $responseData = [
                'record_id' => $this->publicRecordId($recordId),
                'section_id' => $sectionId,
                'page_id' => $pageId,
                'version' => $this->dataService->getRecordVersion($recordId),
                'updated_at' => \DateTimeImmutable::createFromInterface($this->clock->now())->format(\DateTimeInterface::ATOM)
            ];

            return $this->apiResponseFormatter->formatSuccess(
                $responseData,
                'responses/frontend/form_updated'
            );

        } catch (ServiceException $e) {
            return $this->apiResponseFormatter->formatException($e);
        } catch (RequestValidationException $e) {
            // A body that breaks its request schema is the caller's mistake (400), never a server error: the
            // API exception listener builds the standard answer with the list of errors.
            throw $e;
        } catch (\Exception $e) {
            return $this->apiResponseFormatter->formatThrowable(
                $e,
                is_string($request->attributes->get('_route')) ? $request->attributes->get('_route') : null
            );
        }
    }

    /**
     * Delete form data (for authenticated users only)
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function deleteForm(Request $request): JsonResponse
    {
        try {
            // Check authentication
            $currentUser = $this->userContextService->getCurrentUser();
            if (!$currentUser) {
                return $this->apiResponseFormatter->formatError('authentication_required', Response::HTTP_UNAUTHORIZED, messageKey: 'server.auth.authentication_required');
            }

            // Validate request schema (DELETE with JSON body)
            $requestData = $this->validateRequest($request, 'requests/frontend/delete_form', $this->jsonSchemaValidationService);
            $recordPublicId = $this->values->recordIdOf($requestData['record_id'] ?? null);
            $recordId = $this->internalRecordId($recordPublicId);
            $pageId = $this->asIntField($requestData, 'page_id');
            $sectionId = $this->asIntField($requestData, 'section_id');
            $expectedVersion = $this->values->expectedVersionOf($requestData['expected_version'] ?? null);
            $preview = ($requestData['preview'] ?? false) === true;
            $onBehalfOf = $this->participantIdOf($requestData);

            // Validate that the section belongs to the page, is the right type, and the list it sits in offers deleting
            $validation = $this->formValidationService->authorize(FormListGuard::OP_DELETE, $pageId, $sectionId, $preview);
            // A delete for a participant is decided first and reaches only the participant's own records.
            $participantId = $this->onBehalfGuard->participantOf($onBehalfOf, $validation);
            $actingOwnerId = $participantId ?? (int) $currentUser->getId();
            $ownEntriesOnly = $validation->ownEntriesOnly || $participantId !== null;

            // F127: a delete action is bound to ONE data table and may only delete
            // a record of that table. An action that names no table cannot be
            // checked against a record, so it deletes nothing.
            $dataTableId = $validation->dataTableId ?? 0;
            if ($dataTableId <= 0) {
                return $this->apiResponseFormatter->formatError('delete_not_bound', Response::HTTP_BAD_REQUEST, messageKey: 'server.form.delete_not_bound');
            }

            // A record of another table, a deleted record and a missing record all
            // get the same answer.
            $targetRow = $this->dataService->findRecordInTable($dataTableId, $recordId);
            if ($targetRow === null) {
                return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
            }

            // When own_entries_only=false the section shows all users' records.
            // Users may always delete their own records; deleting another user's
            // record requires DELETE permission on the data table. The rule lives
            // in DataAccessSecurityService::canDeleteOwnedRecord() so it stays in
            // lockstep with the list renderer's per-row _can_delete flag.
            $userId = (int) $currentUser->getId();
            $recordOwnerId = $targetRow->getIdUsers();
            $isOwnRecord = $recordOwnerId !== null && $recordOwnerId === $actingOwnerId;
            if ($ownEntriesOnly && !$isOwnRecord) {
                // Another owner looks like not found (same as outside the list boundary).
                return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
            }
            if (!$ownEntriesOnly) {
                $hasDeletePermission = $this->dataAccessSecurityService->hasPermission(
                    $userId,
                    'data_table',
                    $dataTableId,
                    DataAccessSecurityService::PERMISSION_DELETE
                );

                if (!$this->dataAccessSecurityService->canDeleteOwnedRecord($ownEntriesOnly, $isOwnRecord, $hasDeletePermission)) {
                    return $this->apiResponseFormatter->formatError('delete_forbidden', Response::HTTP_FORBIDDEN, messageKey: 'server.form.delete_forbidden');
                }
            }

            // Someone who may delete the entry still only reaches it through the dataset of the list the action
            // belongs to: a record outside it is as good as missing.
            $listContext = $validation->listSectionId !== null
                ? $this->listBoundary->contextFor($validation->page, $validation->effective, $validation->listSectionId)
                : null;
            if ($listContext !== null && $participantId !== null) {
                // On behalf of a participant the dataset is theirs: their records are the ones the list reaches.
                $listContext = $listContext->forParticipant($participantId);
            }
            if ($listContext !== null && !$this->listBoundary->contains($listContext, $recordId)) {
                return $this->apiResponseFormatter->formatError('record_not_found', Response::HTTP_NOT_FOUND, messageKey: 'server.form.record_not_found');
            }

            $expectedVersion = $this->values->requireVersion($expectedVersion);
            $this->assertVersionIsCurrent($recordId, $expectedVersion);

            $context = RecordWriteContext::interactive(
                LookupService::DATA_REVISION_SOURCES_FORM,
                $expectedVersion,
                $listContext !== null ? $this->listBoundary->guard($listContext) : null,
            )->forPage($this->contentRefs->forEffective($validation->effective));
            if ($participantId !== null) {
                $context = $context->withOnBehalfOf($participantId);
            }

            // Delete form data
            $success = $this->dataService->deleteData(
                $dataTableId,
                $recordId,
                $ownEntriesOnly,
                $context,
            );

            if (!$success) {
                return $this->apiResponseFormatter->formatError('delete_failed', Response::HTTP_NOT_FOUND, messageKey: 'server.form.delete_failed');
            }

            return $this->apiResponseFormatter->formatSuccess(
                [
                    'record_id' => $recordPublicId,
                    'section_id' => $sectionId,
                    'page_id' => $pageId,
                    'version' => $this->dataService->getRecordVersion($recordId),
                ],
                'responses/frontend/form_deleted'
            );

        } catch (ServiceException $e) {
            return $this->apiResponseFormatter->formatException($e);
        } catch (RequestValidationException $e) {
            // A body that breaks its request schema is the caller's mistake (400), never a server error: the
            // API exception listener builds the standard answer with the list of errors.
            throw $e;
        } catch (\Exception $e) {
            return $this->apiResponseFormatter->formatThrowable(
                $e,
                is_string($request->attributes->get('_route')) ? $request->attributes->get('_route') : null
            );
        }
    }

    // -- reading the request ------------------------------------------------------------------

    private function isJsonRequest(Request $request): bool
    {
        return str_starts_with((string) $request->headers->get('Content-Type', ''), 'application/json');
    }

    /**
     * The values of a multipart request: every part that is not one of the request's own control fields.
     *
     * @param list<string> $extraControlKeys more control fields of the operation
     * @return array<string, mixed>
     */
    private function multipartFormData(Request $request, array $extraControlKeys = []): array
    {
        $formData = [];
        foreach ($request->request->all() as $key => $value) {
            if (!in_array((string) $key, [...self::MULTIPART_CONTROL_KEYS, ...$extraControlKeys], true)) {
                $formData[(string) $key] = $value;
            }
        }

        return $formData;
    }

    /**
     * The files of the request by the name of the part, as a list each.
     *
     * @return array<string, list<UploadedFile>>
     */
    private function uploadsOf(Request $request): array
    {
        $uploads = [];
        foreach ($request->files->all() as $name => $value) {
            $list = [];
            foreach (is_array($value) ? $value : [$value] as $file) {
                if ($file instanceof UploadedFile) {
                    $list[] = $file;
                }
            }
            if ($list !== []) {
                $uploads[(string) $name] = $list;
            }
        }

        return $uploads;
    }

    private function formOf(FormWriteScope $scope): \App\Service\CMS\Effective\EffectiveForm
    {
        if ($scope->form === null) {
            throw ServiceException::keyed('invalid_section_type', 'server.form.invalid_section_type', Response::HTTP_BAD_REQUEST);
        }

        return $scope->form;
    }

    // -- the record and its files ------------------------------------------------------------

    /**
     * Refuse a save that is based on an older version before an upload is stored. The record lock repeats the check
     * where it cannot be raced; this one only saves the work (and the stored file) of a request that is stale already.
     *
     * @throws ServiceException 409 when the record has a newer version
     */
    /**
     * Optional job public id of the push this write follows. A missing or empty value names none.
     *
     * @param array<array-key, mixed> $body
     */
    private function promptOf(array $body): ?string
    {
        $value = $body['prompt'] ?? null;
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private function withPrompt(RecordWriteContext $context, ?string $prompt, ?int $callerId): RecordWriteContext
    {
        if ($prompt === null || $callerId === null || $callerId < 1) {
            return $context;
        }
        $ref = $this->pushOpen->promptRefFor($callerId, $prompt);

        return $ref === null ? $context : $context->withPromptRef($ref);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function participantIdOf(array $body): ?int
    {
        if (array_key_exists('on_behalf_of_user_id', $body)) {
            throw ServiceException::withText('request_invalid', 'on_behalf_of_user_id is not accepted.', Response::HTTP_BAD_REQUEST);
        }
        $publicId = $this->values->onBehalfOf($body['on_behalf_of'] ?? null);
        if ($publicId === null) {
            return null;
        }
        $id = $this->values->userIdOfPublicId($publicId);
        if ($id === null) {
            throw ServiceException::withText('request_invalid', 'on_behalf_of is unknown.', Response::HTTP_BAD_REQUEST);
        }

        return $id;
    }

    private function internalRecordId(string $publicId): int
    {
        $id = $this->values->recordIdOfPublicId($publicId);
        if ($id === null) {
            throw ServiceException::withText('request_invalid', 'record_id is unknown.', Response::HTTP_BAD_REQUEST);
        }

        return $id;
    }

    private function publicRecordId(int $recordId): string
    {
        $publicId = $this->values->publicIdOfRecord($recordId);
        if ($publicId === null || !PublicId::isValid($publicId)) {
            throw ServiceException::keyed('save_failed', 'server.form.save_failed', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $publicId;
    }

    private function assertVersionIsCurrent(int $recordId, int $expectedVersion): void
    {
        $current = $this->dataService->getRecordVersion($recordId);
        if ($current !== $expectedVersion) {
            throw ServiceException::keyed(
                'stale_version',
                'server.form.stale_version',
                Response::HTTP_CONFLICT,
                ['reason' => 'stale_version', 'record_id' => $this->publicRecordId($recordId), 'expected_version' => $expectedVersion, 'current_version' => $current],
            );
        }
    }
}
