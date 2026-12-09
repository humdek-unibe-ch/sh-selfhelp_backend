<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\Frontend;

use App\Service\CMS\FormFileUploadService;
use App\Service\Core\ServerBuiltString;

/**
 * The template variables of the file cells of a record (`{{<column>__url}}`, `{{<column>__files}}`,
 * `{{<column>__links}}`): the links to the stored files and the HTML that lists them.
 */
class RecordFileTemplateVars
{
    public function __construct(
        private readonly FormFileUploadService $formFiles,
    ) {
    }

    /**
     * For every file-input cell of a record shown by entry-list / entry-record /
     * a data-view row template: `{{field__url}}` (first file), `{{field__files}}`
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
        $recordId = is_numeric($row['record_id'] ?? null) ? (int) $row['record_id'] : 0;
        if ($recordId <= 0 || $tableName === '') {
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
                            '/lists/%d/records/%d/files/%s?page_id=%d&index=%d',
                            $sectionId,
                            $recordId,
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
                        '/lists/%d/records/%d/files/%s?page_id=%d&index=%d',
                        $sectionId,
                        $recordId,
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
