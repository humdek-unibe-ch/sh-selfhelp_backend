<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rules an uploaded form file must meet before it is stored: a finished
 * upload, the size limit, an allowed extension and a content type that fits
 * the extension. {@see FormFileUploadService} calls it for every file it stores.
 */
class FormFileValidator
{
    private const ALLOWED_EXTENSIONS = [
        // Images
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tiff', 'ico',
        // Documents
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'rtf',
        // Archives
        'zip', 'rar', '7z', 'tar', 'gz',
        // Audio and video (recordings)
        'mp3', 'wav', 'ogg', 'm4a', 'webm', 'mp4',
        // Other
        'csv', 'json', 'xml', 'gpx'
    ];

    private const MAX_FILE_SIZE = 25 * 1024 * 1024; // 25MB per file

    /**
     * Validate an uploaded file
     *
     * @param UploadedFile $file The file to validate
     * @throws ServiceException
     */
    public function validateFile(UploadedFile $file): void
    {
        // Check if file was uploaded successfully
        if (!$file->isValid()) {
            throw ServiceException::withText(
                'file_upload_failed',
                'File upload failed: ' . $file->getErrorMessage(),
                Response::HTTP_BAD_REQUEST
            );
        }

        // Check file size
        if ($file->getSize() > self::MAX_FILE_SIZE) {
            throw ServiceException::withText(
                'file_too_large',
                'File size exceeds limit of ' . (self::MAX_FILE_SIZE / 1024 / 1024) . 'MB',
                Response::HTTP_BAD_REQUEST
            );
        }

        // Check file extension
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, self::ALLOWED_EXTENSIONS)) {
            throw ServiceException::withText(
                'file_type_not_allowed',
                'File type not allowed. Allowed types: ' . implode(', ', self::ALLOWED_EXTENSIONS),
                Response::HTTP_BAD_REQUEST
            );
        }

        // Additional security check: verify file content matches extension
        $this->validateFileContent($file, $extension);
    }

    /**
     * Validate file content matches the extension
     *
     * @param UploadedFile $file The file to validate
     * @param string $extension The file extension
     * @throws ServiceException
     */
    private function validateFileContent(UploadedFile $file, string $extension): void
    {
        $mimeType = $file->getMimeType();

        // Basic MIME type validation based on extension
        $allowedMimeTypes = [
            // Images
            'jpg' => ['image/jpeg', 'image/jpg'],
            'jpeg' => ['image/jpeg', 'image/jpg'],
            'png' => ['image/png'],
            'gif' => ['image/gif'],
            'webp' => ['image/webp'],
            'svg' => ['image/svg+xml', 'text/plain'],
            'bmp' => ['image/bmp'],
            'tiff' => ['image/tiff'],
            'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'],
            // Documents
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xls' => ['application/vnd.ms-excel'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'ppt' => ['application/vnd.ms-powerpoint'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'txt' => ['text/plain'],
            'rtf' => ['application/rtf', 'text/rtf'],
            // Archives
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'rar' => ['application/x-rar-compressed', 'application/x-rar'],
            '7z' => ['application/x-7z-compressed'],
            'tar' => ['application/x-tar'],
            'gz' => ['application/gzip', 'application/x-gzip'],
            // Other
            // Audio and video
            'mp3' => ['audio/mpeg'],
            'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'],
            'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],
            'm4a' => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
            'webm' => ['audio/webm', 'video/webm'],
            'mp4' => ['video/mp4', 'audio/mp4'],
            // Other
            'csv' => ['text/csv', 'application/csv', 'text/plain'],
            'json' => ['application/json', 'text/plain'],
            'xml' => ['application/xml', 'text/xml', 'text/plain'],
            'gpx' => ['application/gpx+xml', 'application/xml', 'text/xml', 'text/plain'],
        ];

        if (!isset($allowedMimeTypes[$extension]) || !in_array($mimeType, $allowedMimeTypes[$extension])) {
            throw ServiceException::withText(
                'file_content_mismatch',
                'File content does not match the file extension',
                Response::HTTP_BAD_REQUEST
            );
        }
    }
}
