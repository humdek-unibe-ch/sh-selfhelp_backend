<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\FormWrite;

use App\Exception\ServiceException;
use App\Service\CMS\Effective\FormWriteScope;
use App\Service\CMS\FormFileUploadService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The uploaded files of a form write: stores the files of an accepted request and names them in the values to
 * write, merges them with what the record already holds (keep, remove, replace, add), and removes the files of a
 * write that did not happen.
 */
class FormWriteFiles
{
    public function __construct(
        private readonly FormFileUploadService $formFileUploadService,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Store the uploaded files of the (already validated) request and name them in the values to write.
     * A single-file field is replaced; a multi-file field stores only the new uploads here —
     * {@see withFileOps()} merges them with what the record already holds.
     *
     * @param array<string, mixed> $data values by storage key
     * @param array<string, list<UploadedFile>> $files storage key => files
     * @param list<string|list<string>> $stored receives every stored path, so a failed write can remove them again
     * @return array<string, mixed>
     */
    public function withStoredFiles(array $data, array $files, FormWriteScope $scope, int $userId, int $sectionId, array &$stored): array
    {
        $form = $this->formOf($scope);
        foreach ($files as $key => $list) {
            $input = $form->input($key);
            if ($input === null) {
                continue;
            }
            // The directory of an upload is named by the input; the stored value names the file.
            $processed = $this->formFileUploadService->processUploadedFiles([$input->name => $list], $userId, $sectionId);
            if (!isset($processed[$input->name])) {
                continue;
            }
            $paths = $processed[$input->name];
            if (is_array($paths)) {
                $names = array_values(array_filter($paths, 'is_string'));
                $stored[] = $names;
                // Same flags as withFileOps: escaped slashes break str_contains(UPLOAD_DIR).
                $data[$key] = json_encode($names, JSON_UNESCAPED_SLASHES) ?: '[]';
            } elseif (is_string($paths)) {
                $stored[] = $paths;
                $data[$key] = $paths;
            }
        }

        return $data;
    }

    /**
     * Apply keep / remove / replace / add for file fields on update (contract 4).
     * Untouched fields stay out of `$data` so the existing cell is kept.
     * Old bytes are never deleted here: history still names them.
     *
     * @param array<string, mixed> $data
     * @param array<string, array{remove: bool, remove_indexes: list<int>}> $ops
     * @param array<string, list<UploadedFile>> $uploads
     * @return array<string, mixed>
     */
    public function withFileOps(array $data, array $ops, array $uploads, FormWriteScope $scope, ?int $recordId): array
    {
        if ($recordId === null || $recordId <= 0) {
            return $data;
        }
        $form = $this->formOf($scope);
        $keys = array_unique([...array_keys($ops), ...array_keys($uploads)]);
        foreach ($keys as $key) {
            $input = $form->input($key);
            if ($input === null || !$input->isFile) {
                continue;
            }
            $cell = $this->formFileUploadService->cellValue($recordId, $input->name)
                ?? $this->formFileUploadService->cellValue($recordId, $key);
            $existing = $cell !== null ? FormFileUploadService::keysIn($cell) : [];
            $op = $ops[$key] ?? null;
            if ($op !== null && $op['remove']) {
                $existing = [];
            } elseif ($op !== null && $op['remove_indexes'] !== []) {
                $drop = array_flip($op['remove_indexes']);
                $kept = [];
                foreach ($existing as $i => $logical) {
                    if (!isset($drop[$i])) {
                        $kept[] = $logical;
                    }
                }
                $existing = $kept;
            }

            $newRaw = isset($data[$key]) && is_string($data[$key]) ? $data[$key] : '';
            $newKeys = $newRaw !== '' ? FormFileUploadService::keysIn($newRaw) : [];
            $multi = ($input->maxFiles ?? 1) > 1;
            if ($newKeys !== []) {
                // Replace (single) or append (multi) after any removals.
                $merged = $multi ? [...$existing, ...$newKeys] : $newKeys;
            } elseif ($op !== null) {
                $merged = $existing;
            } else {
                continue; // upload-only path already wrote $data[$key]
            }

            if (count($merged) === 0) {
                $data[$key] = '';
            } elseif (count($merged) === 1 && !$multi) {
                $data[$key] = $merged[0];
            } else {
                $data[$key] = json_encode($merged, JSON_UNESCAPED_SLASHES) ?: '[]';
            }
        }

        return $data;
    }

    /**
     * Remove files that were stored for a write that did not happen.
     *
     * @param list<string|list<string>> $stored
     */
    public function discardStoredFiles(array $stored): void
    {
        if ($stored === []) {
            return;
        }
        try {
            $this->formFileUploadService->deleteFiles($stored);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not remove the files of a refused write: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    private function formOf(FormWriteScope $scope): \App\Service\CMS\Effective\EffectiveForm
    {
        if ($scope->form === null) {
            throw ServiceException::withText('invalid_section_type_submission', 'Invalid section type for submission', Response::HTTP_BAD_REQUEST);
        }

        return $scope->form;
    }
}
