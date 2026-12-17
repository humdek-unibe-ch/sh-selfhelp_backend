<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

namespace App\Service\CMS\FormWrite;

use App\Exception\ServiceException;
use App\Repository\DataRowRepository;
use App\Repository\UserRepository;
use App\Service\CMS\DataService;
use App\Service\Core\PublicId;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the values of a form request strictly: the ids, the version the person saw, the participant, the flags
 * and the translatable values. Nothing is coerced, so a malformed value never turns into "absent" and skips a
 * check; a bad one is refused with 400.
 */
class FormRequestValues
{
    public function __construct(
        private readonly DataRowRepository $dataRows,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * An id of the request: a whole number of 1 or more, as an integer or as digits of a multipart text.
     *
     * @throws ServiceException 400 when it is missing or malformed
     */
    public function idOf(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1) {
            return (int) $value;
        }

        throw ServiceException::withText('page_section_required', 'page_id and section_id are required', Response::HTTP_BAD_REQUEST);
    }

    /**
     * The `on_behalf_of` of the request (contract C6): absent is null; a present value is a public id.
     * Nothing is coerced, so a malformed value can never turn into "no participant".
     *
     * @throws ServiceException 400 `request_invalid` when a value is present and malformed
     */
    public function onBehalfOf(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && PublicId::isValid($value)) {
            return $value;
        }

        throw ServiceException::withText(
            'request_invalid',
            'on_behalf_of must be a public id.',
            Response::HTTP_BAD_REQUEST,
            ['reason' => 'request_invalid'],
        );
    }

    /**
     * The public id of a record named by `update_based_on.record_id` or a delete body.
     *
     * @throws ServiceException 400 `request_invalid` when it is not a public id
     */
    public function recordIdOf(mixed $value): string
    {
        if (is_string($value) && PublicId::isValid($value)) {
            return $value;
        }

        throw ServiceException::withText('request_invalid', 'record_id must be a public id.', Response::HTTP_BAD_REQUEST, ['reason' => 'request_invalid']);
    }

    /**
     * The integer user id of a public id, or null when none exists.
     */
    public function userIdOfPublicId(string $publicId): ?int
    {
        return $this->users->findIdByPublicId($publicId);
    }

    /**
     * The integer record id of a public id, or null when none exists.
     */
    public function recordIdOfPublicId(string $publicId): ?int
    {
        return $this->dataRows->findIdByPublicId($publicId);
    }

    /**
     * The public id of an internal record, or null when none exists.
     */
    public function publicIdOfRecord(int $recordId): ?string
    {
        return $this->dataRows->findPublicIdById($recordId);
    }

    /**
     * The version the person saw, read strictly: exactly a whole number of 1 or more, as a number or as the digits of a
     * multipart text. Nothing is coerced: a float, a negative number, zero or a text with anything but digits fails
     * here (400), so none of them can turn into "no version" and skip the conflict check. A value that is absent is
     * null; {@see self::requireVersion()} refuses that once the request is known to be allowed.
     *
     * @throws ServiceException 400 when a value is present and malformed
     */
    public function expectedVersionOf(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/', $value) === 1) {
            return (int) $value;
        }

        throw ServiceException::withText(
            'invalid_expected_version',
            'expected_version must be a whole number of 1 or more.',
            Response::HTTP_BAD_REQUEST,
            ['reason' => 'invalid_expected_version'],
        );
    }

    /**
     * An update or a delete always names the version the person saw. Asked once the page, the section, the payload and
     * the target are known to be acceptable, and always before an upload is stored or a row is written.
     *
     * @throws ServiceException 400 when the request carries no version
     */
    public function requireVersion(?int $expectedVersion): int
    {
        if ($expectedVersion === null) {
            throw ServiceException::withText(
                'expected_version_required',
                'The version of the entry you are changing is required (expected_version).',
                Response::HTTP_BAD_REQUEST,
                ['reason' => 'expected_version_required'],
            );
        }

        return $expectedVersion;
    }

    /**
     * A multipart flag (`preview`): only `1` and `true` switch it on.
     */
    public function flagOf(mixed $value): bool
    {
        return $value === true || $value === 1 || (is_string($value) && in_array(strtolower($value), ['1', 'true'], true));
    }

    /**
     * Put the submitted values into the shape every client gets stored the same way.
     *
     * A multipart request carries every value as text, so a translatable value arrives as the JSON text of
     * its `[{language_id, value}, ...]` list, where a JSON request carries the list itself. It is decoded
     * here, and {@see DataService} then stores one cell per language (the text of the list used to be stored
     * as one cell and was shown as JSON).
     *
     * @param array<string, mixed> $formData
     * @return array<string, mixed>
     */
    public function normalizeFormData(array $formData, bool $isMultipart): array
    {
        if (!$isMultipart) {
            return $formData;
        }
        foreach ($formData as $name => $value) {
            $translations = $this->translationListOf($value);
            if ($translations !== null) {
                $formData[$name] = $translations;
            }
        }

        return $formData;
    }

    /**
     * The `[{language_id, value}, ...]` list a JSON text holds, or null when the value is anything else.
     *
     * @return list<array{language_id: int, value: string}>|null
     */
    private function translationListOf(mixed $value): ?array
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if ($text === '' || $text[0] !== '[' || !str_ends_with($text, ']')) {
            return null;
        }

        $decoded = json_decode($text, true);
        if (!is_array($decoded) || $decoded === [] || !array_is_list($decoded)) {
            return null;
        }

        $translations = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !is_int($entry['language_id'] ?? null) || !is_string($entry['value'] ?? null)) {
                return null;
            }
            $translations[] = ['language_id' => $entry['language_id'], 'value' => $entry['value']];
        }

        return $translations;
    }
}
