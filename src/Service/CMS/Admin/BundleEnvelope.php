<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Exception\ServiceException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The envelope every bundle has: `{ format, version, exported_at, core_version, <payload members> }`.
 *
 * A page bundle (`tpfwb/page-bundle`, members `pages`, `cms_app`, `data_tables`) and a section bundle
 * (`tpfwb/section-bundle`, member `sections`) share it. The import refuses another `format` (`400 bundle_format`,
 * naming the expected one) and any `version` but {@see self::VERSION} (`400 bundle_version`). There is no path for an
 * older bundle and none for a bare array of sections: they are refused, so a bundle is read in one shape only.
 */
final class BundleEnvelope
{
    /** The only version this core exports and imports. */
    public const VERSION = '3.0';

    public const FORMAT_PAGE = 'tpfwb/page-bundle';
    public const FORMAT_SECTION = 'tpfwb/section-bundle';
    public const FORMAT_NAVIGATION = 'tpfwb/navigation-bundle';
    public const FORMAT_ASSET = 'tpfwb/asset-bundle';
    public const FORMAT_ACTION = 'tpfwb/action-bundle';

    /** The answer code of a bundle of another kind, or of no bundle at all (a bare list). */
    public const CODE_FORMAT = 'bundle_format';

    /** The answer code of a bundle of another version. */
    public const CODE_VERSION = 'bundle_version';

    /** The answer code of a reference (`@section:<name>`, `@table:<name>`, `@group:<name>` ...) the bundle or this install cannot resolve. */
    public const CODE_REFERENCE = 'bundle_reference';

    /** The answer code of a bundle that has other problems than references: an entry that cannot be written. */
    public const CODE_INVALID = 'bundle_invalid';

    private function __construct()
    {
    }

    /**
     * The envelope around the payload members of an export.
     *
     * @param array<string, mixed> $payload the members after the envelope's own
     * @return array<string, mixed>
     */
    public static function wrap(string $format, string $coreVersion, \DateTimeImmutable $exportedAt, array $payload): array
    {
        return [
            'format' => $format,
            'version' => self::VERSION,
            'exported_at' => $exportedAt->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            'core_version' => $coreVersion,
        ] + $payload;
    }

    /**
     * Refuses a body that is no bundle of the expected kind and version.
     *
     * @param string $format the format the import reads, one of the `FORMAT_*` constants
     * @throws ServiceException 400 `bundle_format` or `bundle_version`
     */
    public static function assertImportable(mixed $bundle, string $format): void
    {
        if (!is_array($bundle) || array_is_list($bundle)) {
            throw self::refusal(self::CODE_FORMAT, $format, null, 'The body is not a bundle: it must be an object with "format" and "version".');
        }
        $found = $bundle['format'] ?? null;
        if ($found !== $format) {
            throw self::refusal(self::CODE_FORMAT, $format, is_scalar($found) ? (string) $found : null, sprintf('This import reads "%s" bundles.', $format));
        }
        $version = $bundle['version'] ?? null;
        if ($version !== self::VERSION) {
            throw self::refusal(self::CODE_VERSION, self::VERSION, is_scalar($version) ? (string) $version : null, sprintf('Only bundles of version "%s" can be imported. Export the bundle again with this version.', self::VERSION));
        }
    }

    /**
     * A refusal of references: every reference the bundle names and nobody can resolve, with where it stands.
     *
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param list<array{path: string, code: string, message: string}> $warnings
     */
    public static function referenceRefusal(array $errors, array $warnings = []): ServiceException
    {
        return new ServiceException(
            self::CODE_REFERENCE,
            Response::HTTP_BAD_REQUEST,
            ['code' => self::CODE_REFERENCE, 'errors' => $errors, 'warnings' => $warnings],
        );
    }

    /**
     * The refusal of an import that lists every problem it found (all or nothing): `bundle_reference` when each
     * problem is a reference nobody can resolve, `bundle_invalid` when any other problem is among them. Every entry
     * carries its own code, so a client reads the cause from the list.
     *
     * @param list<array{path: string, code: string, message: string}> $errors
     * @param list<array{path: string, code: string, message: string}> $warnings
     */
    public static function problemsRefusal(array $errors, array $warnings = []): ServiceException
    {
        $code = array_unique(array_column($errors, 'code')) === [self::CODE_REFERENCE] ? self::CODE_REFERENCE : self::CODE_INVALID;

        return new ServiceException($code, Response::HTTP_BAD_REQUEST, ['code' => $code, 'errors' => $errors, 'warnings' => $warnings]);
    }

    private static function refusal(string $code, string $expected, ?string $received, string $detail): ServiceException
    {
        return new ServiceException(
            $code,
            Response::HTTP_BAD_REQUEST,
            ['code' => $code, 'expected' => $expected, 'received' => $received, 'detail' => $detail],
        );
    }
}
