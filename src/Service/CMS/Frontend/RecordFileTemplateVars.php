<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\CMS\FormFieldKeyResolver;
use App\Service\CMS\FormFileUploadService;
use App\Service\Core\PublicId;
use App\Service\Core\ServerBuiltString;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The template variables of the file cells of a record (`{{<column>__url}}`, `{{<column>__files}}`,
 * `{{<column>__links}}`): the links to the stored files and the HTML that lists them.
 */
class RecordFileTemplateVars
{
    public function __construct(
        private readonly FormFileUploadService $formFiles,
        private readonly FormFieldKeyResolver $fieldKeys,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * For every file-input cell of a record shown by a data-view
     * row template: `{{field__url}}` (first file), `{{field__files}}`
     * (JSON list) and `{{field__links}}` (HTML `<a>` list for the `text` style).
     * URLs are section-scoped; names are HTML-escaped. Never a storage path.
     * The same string for every viewer of that page (rule 3.6b): access is
     * decided on the file request, nothing per-caller enters the page cache.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function withFileTemplateVars(array $row, int $sectionId, int $pageId, string $tableName): array
    {
        $recordId = is_string($row['public_id'] ?? null) && PublicId::isValid($row['public_id'])
            ? $row['public_id']
            : (is_string($row['record_id'] ?? null) && PublicId::isValid($row['record_id']) ? $row['record_id'] : '');
        if ($recordId === '' || $tableName === '') {
            return $row;
        }

        foreach ($row as $key => $value) {
            if ($key === '' || str_contains($key, '.') || str_starts_with($key, '_')) {
                continue;
            }
            // Structured file cells (already shaped for list display) expose
            // their section-scoped URL directly for {{field__url}}.
            if (is_array($value) && isset($value['files']) && is_array($value['files'])) {
                $files = [];
                foreach ($value['files'] as $i => $file) {
                    if (!is_array($file)) {
                        continue;
                    }
                    $files[] = [
                        'index' => is_numeric($file['index'] ?? null) ? (int) $file['index'] : (int) $i,
                        'name' => is_string($file['name'] ?? null) ? $file['name'] : '',
                        'mime' => is_string($file['mime'] ?? null) ? $file['mime'] : null,
                        'size' => is_numeric($file['size'] ?? null) ? (int) $file['size'] : 0,
                        'url' => sprintf(
                            '/lists/%d/records/%s/files/%s?page_id=%d&index=%d',
                            $sectionId,
                            rawurlencode($recordId),
                            rawurlencode((string) $key),
                            $pageId,
                            is_numeric($file['index'] ?? null) ? (int) $file['index'] : (int) $i,
                        ),
                    ];
                }
                $row[$key . '__url'] = new ServerBuiltString($files[0]['url'] ?? '');
                $row[$key . '__files'] = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
                $row[$key . '__links'] = new ServerBuiltString(self::fileLinksHtml($files));
                continue;
            }
            $text = is_scalar($value) ? (string) $value : '';
            if ($text === '' || !\App\Service\CMS\FormFileUploadService::cellHoldsFiles($text)) {
                continue;
            }
            if (!$this->formFiles->isFileInputField($key, $tableName)) {
                continue;
            }
            $keys = \App\Service\CMS\FormFileUploadService::keysIn($text);
            $files = [];
            foreach ($keys as $i => $logical) {
                $absolute = $this->formFiles->resolveKey($logical);
                if ($absolute === null) {
                    continue;
                }
                $files[] = [
                    'index' => $i,
                    'name' => $this->formFiles->originalName($absolute),
                    'mime' => mime_content_type($absolute) ?: null,
                    'size' => (int) filesize($absolute),
                    'url' => sprintf(
                        '/lists/%d/records/%s/files/%s?page_id=%d&index=%d',
                        $sectionId,
                        rawurlencode($recordId),
                        rawurlencode($key),
                        $pageId,
                        $i,
                    ),
                ];
            }
            $row[$key . '__url'] = new ServerBuiltString($files[0]['url'] ?? '');
            $row[$key . '__files'] = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
            $row[$key . '__links'] = new ServerBuiltString(self::fileLinksHtml($files));
        }

        return $row;
    }

    /**
     * File variables of a `data_config` row. A file field whose input has
     * `files_public` on gets `__url`, `__files` and `__links` with the public
     * form-file URLs; a field without `files_public` gets none of the three.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function withPublicFileVars(array $row, string $tableName): array
    {
        $recordId = is_string($row['public_id'] ?? null) && PublicId::isValid($row['public_id'])
            ? $row['public_id']
            : (is_string($row['record_id'] ?? null) && PublicId::isValid($row['record_id']) ? $row['record_id'] : '');
        if ($recordId === '' || $tableName === '') {
            return $row;
        }

        $nameToKey = $this->fieldKeys->getNameToFieldKey($tableName);
        $keyToName = $this->fieldKeys->getFieldKeyToName($tableName);
        foreach ($row as $key => $value) {
            $key = (string) $key;
            if ($key === '' || str_contains($key, '.') || str_starts_with($key, '_')) {
                continue;
            }
            if (!$this->formFiles->isFileInputField($key, $tableName)) {
                continue;
            }
            $fieldKey = $nameToKey[$key] ?? $key;
            if (!$this->filesPublic($fieldKey)) {
                continue;
            }
            $field = $keyToName[$fieldKey] ?? $key;
            $text = is_scalar($value) ? (string) $value : '';
            if ($text === '' || !FormFileUploadService::cellHoldsFiles($text)) {
                continue;
            }
            $keys = FormFileUploadService::keysIn($text);
            $files = [];
            foreach ($keys as $i => $logical) {
                $absolute = $this->formFiles->resolveKey($logical);
                if ($absolute === null) {
                    continue;
                }
                $files[] = [
                    'index' => $i,
                    'name' => $this->formFiles->originalName($absolute),
                    'mime' => mime_content_type($absolute) ?: null,
                    'size' => (int) filesize($absolute),
                    'url' => sprintf(
                        '/cms-api/v1/forms/files/%s/%s',
                        rawurlencode($recordId),
                        rawurlencode($field),
                    ),
                ];
            }
            $row[$field . '__url'] = $files[0]['url'] ?? '';
            $row[$field . '__files'] = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
            $row[$field . '__links'] = new ServerBuiltString(self::fileLinksHtml($files));
            if ($field !== $key) {
                $row[$key . '__url'] = $row[$field . '__url'];
                $row[$key . '__files'] = $row[$field . '__files'];
                $row[$key . '__links'] = $row[$field . '__links'];
            }
        }

        return $row;
    }

    private function filesPublic(string $fieldKey): bool
    {
        if (!str_starts_with($fieldKey, FormFieldKeyResolver::FIELD_KEY_PREFIX)) {
            return false;
        }

        return $this->entityManager->getConnection()->fetchOne(
            'SELECT sft.content FROM section_properties sft JOIN fields f ON f.id = sft.id_fields'
            . " WHERE sft.id_sections = :section AND f.name = 'files_public' LIMIT 1",
            ['section' => (int) substr($fieldKey, strlen(FormFieldKeyResolver::FIELD_KEY_PREFIX))],
        ) === '1';
    }

    /**
     * Ready HTML for the `text` style: one `<a>` per file (escaped name, same
     * section-scoped URL as `__files`). Empty string when there are no files.
     *
     * @param array<mixed> $files
     */
    public static function fileLinksHtml(array $files): string
    {
        $parts = [];
        foreach ($files as $file) {
            if (!is_array($file)) {
                continue;
            }
            $url = is_string($file['url'] ?? null) ? $file['url'] : '';
            if ($url === '') {
                continue;
            }
            $name = is_string($file['name'] ?? null) && $file['name'] !== '' ? $file['name'] : $url;
            $parts[] = sprintf(
                '<a href="%s">%s</a>',
                htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                htmlspecialchars($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            );
        }

        return $parts === [] ? '' : implode('<br>', $parts);
    }
}
