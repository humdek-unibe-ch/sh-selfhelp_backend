<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Controller\Api\V1\Admin;

use App\Controller\Trait\RequestValidatorTrait;
use App\Exception\ServiceException;
use App\Service\CMS\Translation\Exchange\TranslationExportService;
use App\Service\CMS\Translation\Exchange\TranslationImportService;
use App\Service\CMS\Translation\TranslationKind;
use App\Service\CMS\Translation\TranslationReader;
use App\Service\CMS\Translation\TranslationSaveService;
use App\Service\CMS\Translation\TranslationUnpublishedService;
use App\Service\Core\ApiResponseFormatter;
use App\Service\JSON\JsonSchemaValidationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Translations screen of the admin: what is missing in a language, one place to fill it in, which pages hold
 * translated text that is not yet published, and the export and import of a file for a professional translator. The
 * routes only carry what the screen needs; the rights of each text are the rights of its item (a page, an action, a
 * menu item, a record), checked by the services.
 */
class AdminTranslationController extends AbstractController
{
    use RequestValidatorTrait;

    public const DEFAULT_PER_PAGE = 25;
    public const MAX_PER_PAGE = 100;
    public const QUERY_MIN_LENGTH = 2;
    public const QUERY_MAX_LENGTH = 100;

    public function __construct(
        private readonly TranslationReader $reader,
        private readonly TranslationSaveService $saver,
        private readonly TranslationUnpublishedService $unpublished,
        private readonly TranslationExportService $exporter,
        private readonly TranslationImportService $importer,
        private readonly ApiResponseFormatter $responseFormatter,
        private readonly JsonSchemaValidationService $jsonSchemaValidationService,
    ) {
    }

    /**
     * GET /cms-api/v1/admin/translations/entries
     *
     * One page of the translatable texts for a target language (`language_id`), the missing ones by default.
     */
    public function getEntries(Request $request): JsonResponse
    {
        try {
            $query = $request->query->all();

            $languageId = self::integerParameter($query['language_id'] ?? null);
            if ($languageId === null) {
                throw new ServiceException(
                    TranslationReader::ERROR_INVALID_LANGUAGE,
                    Response::HTTP_BAD_REQUEST,
                    ['code' => TranslationReader::ERROR_INVALID_LANGUAGE, 'language_id' => null],
                );
            }

            $kind = self::stringParameter($query['kind'] ?? null);
            if ($kind !== null && !TranslationKind::isKind($kind)) {
                throw ServiceException::withText('invalid_kind', 'kind must be one of: ' . implode(', ', TranslationKind::ALL), Response::HTTP_BAD_REQUEST);
            }

            $status = self::stringParameter($query['status'] ?? null) ?? TranslationReader::STATUS_MISSING;
            if ($status !== TranslationReader::STATUS_MISSING && $status !== TranslationReader::STATUS_ALL) {
                throw ServiceException::withText('invalid_status', 'status must be missing or all', Response::HTTP_BAD_REQUEST);
            }

            $text = self::stringParameter($query['q'] ?? null);
            $text = $text === null ? null : trim($text);
            if ($text === '') {
                $text = null;
            }
            if ($text !== null && (mb_strlen($text) < self::QUERY_MIN_LENGTH || mb_strlen($text) > self::QUERY_MAX_LENGTH)) {
                throw ServiceException::withText(
                    'invalid_query',
                    'q must have between ' . self::QUERY_MIN_LENGTH . ' and ' . self::QUERY_MAX_LENGTH . ' characters',
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $page = array_key_exists('page', $query) ? self::integerParameter($query['page']) : 1;
            $perPage = array_key_exists('per_page', $query) ? self::integerParameter($query['per_page']) : self::DEFAULT_PER_PAGE;
            if ($page === null || $page < 1 || $perPage === null || $perPage < 1 || $perPage > self::MAX_PER_PAGE) {
                throw ServiceException::withText('invalid_paging', 'page must be 1 or more and per_page between 1 and ' . self::MAX_PER_PAGE, Response::HTTP_BAD_REQUEST);
            }

            return $this->responseFormatter->formatSuccess(
                $this->reader->entries($languageId, $kind, $status, $text, $page, $perPage),
                'responses/admin/translations/entries',
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * GET /cms-api/v1/admin/translations/summary
     *
     * How many texts are missing, per real language except the default and per kind.
     */
    public function getSummary(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess($this->reader->summary(), 'responses/admin/translations/summary');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * GET /cms-api/v1/admin/translations/unpublished
     *
     * The pages whose draft holds translated text that the published copy does not.
     */
    public function getUnpublished(): JsonResponse
    {
        try {
            return $this->responseFormatter->formatSuccess($this->unpublished->pages(), 'responses/admin/translations/unpublished');
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * PUT /cms-api/v1/admin/translations/entries
     *
     * Saves up to 200 texts of one language; every text has its own result.
     */
    public function saveEntries(Request $request): JsonResponse
    {
        try {
            $data = $this->validateRequest($request, 'requests/admin/save_translation_entries', $this->jsonSchemaValidationService);

            $entries = [];
            foreach ($this->asListOfArrays($data['entries'] ?? []) as $entry) {
                $entries[] = [
                    'unit_id' => $this->asStringField($entry, 'unit_id'),
                    'value' => $this->asStringField($entry, 'value'),
                    'source_hash' => $this->asStringField($entry, 'source_hash'),
                    'seen_target_hash' => $this->asStringField($entry, 'seen_target_hash'),
                    'expected_version' => $this->asIntOrNullField($entry, 'expected_version'),
                    'context_page_id' => $this->asIntOrNullField($entry, 'context_page_id'),
                ];
            }

            return $this->responseFormatter->formatSuccess(
                $this->saver->save(
                    $this->asIntField($data, 'language_id'),
                    $this->asStringOrNullField($data, 'queued_jobs'),
                    $entries,
                ),
                'responses/admin/translations/save_result',
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * GET /cms-api/v1/admin/translations/export
     *
     * A file of the texts the caller may read for one target language (XLIFF 1.2 or CSV).
     */
    public function export(Request $request): Response
    {
        try {
            $query = $request->query->all();
            $languageId = self::integerParameter($query['language_id'] ?? null);
            if ($languageId === null) {
                throw new ServiceException(
                    TranslationReader::ERROR_INVALID_LANGUAGE,
                    Response::HTTP_BAD_REQUEST,
                    ['code' => TranslationReader::ERROR_INVALID_LANGUAGE, 'language_id' => null],
                );
            }
            $format = self::stringParameter($query['format'] ?? null) ?? TranslationExportService::FORMAT_XLIFF;
            $kind = self::stringParameter($query['kind'] ?? null);
            if ($kind !== null && !TranslationKind::isKind($kind)) {
                throw ServiceException::withText('invalid_kind', 'kind must be one of: ' . implode(', ', TranslationKind::ALL), Response::HTTP_BAD_REQUEST);
            }
            $status = self::stringParameter($query['status'] ?? null) ?? TranslationReader::STATUS_MISSING;

            $file = $this->exporter->export($languageId, $format, $kind, $status);

            return new Response($file['content'], Response::HTTP_OK, [
                'Content-Type' => $file['content_type'],
                'Content-Disposition' => 'attachment; filename="' . $file['filename'] . '"',
            ]);
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/translations/import/preview
     *
     * Reads the uploaded file and says what an apply would do; nothing is written. The optional form field
     * `context_page_id` names the page the texts of sections are applied through.
     */
    public function importPreview(Request $request): JsonResponse
    {
        try {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                throw ServiceException::withText('file_required', 'A file is required in the "file" field.', Response::HTTP_BAD_REQUEST);
            }

            return $this->responseFormatter->formatSuccess(
                $this->importer->preview($file, self::integerParameter($request->request->get('context_page_id'))),
                'responses/admin/translations/import_preview',
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /**
     * POST /cms-api/v1/admin/translations/import/apply
     *
     * Reads the uploaded file again, then writes every new and changed line and every accepted conflict. The optional
     * form field `context_page_id` names the page the texts of sections are applied through.
     */
    public function importApply(Request $request): JsonResponse
    {
        try {
            $file = $request->files->get('file');
            if (!$file instanceof UploadedFile) {
                throw ServiceException::withText('file_required', 'A file is required in the "file" field.', Response::HTTP_BAD_REQUEST);
            }

            $acceptRaw = $request->request->get('accept', '[]');
            if (!is_string($acceptRaw)) {
                throw ServiceException::withText('invalid_accept', 'accept must be a JSON list of unit ids.', Response::HTTP_BAD_REQUEST);
            }
            $acceptDecoded = json_decode($acceptRaw, true);
            if (!is_array($acceptDecoded)) {
                throw ServiceException::withText('invalid_accept', 'accept must be a JSON list of unit ids.', Response::HTTP_BAD_REQUEST);
            }
            $accept = [];
            foreach ($acceptDecoded as $unitId) {
                if (!is_string($unitId) || $unitId === '') {
                    throw ServiceException::withText('invalid_accept', 'accept must be a JSON list of unit ids.', Response::HTTP_BAD_REQUEST);
                }
                $accept[] = $unitId;
            }

            $queuedJobs = $request->request->get('queued_jobs');
            $queuedJobs = is_string($queuedJobs) && $queuedJobs !== '' ? $queuedJobs : null;

            return $this->responseFormatter->formatSuccess(
                $this->importer->apply($file, $accept, $queuedJobs, self::integerParameter($request->request->get('context_page_id'))),
                'responses/admin/translations/save_result',
            );
        } catch (\Throwable $e) {
            return $this->responseFormatter->formatThrowable($e);
        }
    }

    /** A query parameter as an integer; null when it is missing or not a whole number. */
    private static function integerParameter(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,9}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /** A query parameter as a string; null when it is missing or not a string. */
    private static function stringParameter(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
