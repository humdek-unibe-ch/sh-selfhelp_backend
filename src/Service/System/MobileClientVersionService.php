<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\System;

use App\Service\CMS\Frontend\PageService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class MobileClientVersionService
{
    public const ERROR_UPDATE_REQUIRED = 'client_update_required';

    private const VERSION_PATTERN = '/\A(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'
        . '(?:-((?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*))?\z/';

    private readonly string $minimum;
    private readonly string $recommended;

    public function __construct(
        #[Autowire('%selfhelp_mobile_app_minimum_version_default%')] string $minimumDefault,
        #[Autowire('%selfhelp_mobile_app_recommended_version_default%')] string $recommendedDefault,
        #[Autowire('%selfhelp.mobile_app.minimum_version%')] string $minimumOverride,
        #[Autowire('%selfhelp.mobile_app.recommended_version%')] string $recommendedOverride,
        private readonly MobileAppTextService $texts,
        #[Autowire(lazy: true)] private readonly PageService $pages,
        LoggerInterface $logger,
    ) {
        $this->minimum = self::raise(
            $minimumDefault, $minimumOverride, 'SELFHELP_MOBILE_APP_MINIMUM_VERSION', $logger,
        );
        $recommended = self::raise(
            $recommendedDefault, $recommendedOverride, 'SELFHELP_MOBILE_APP_RECOMMENDED_VERSION', $logger,
        );
        $this->recommended = self::compare($recommended, $this->minimum) < 0 ? $this->minimum : $recommended;
    }

    public function requiresUpdate(?string $version): bool
    {
        return $version === null || !self::isVersion($version) || self::compare($version, $this->minimum) < 0;
    }

    public function hasRecommendedUpdate(?string $version): bool
    {
        return $version !== null
            && !$this->requiresUpdate($version)
            && self::compare($version, $this->recommended) < 0;
    }

    /**
     * @return array{
     *     minimum_version: string,
     *     recommended_version: string,
     *     texts: array<string, string>
     * }
     */
    public function getInfo(?int $languageId): array
    {
        return [
            'minimum_version' => $this->minimum,
            'recommended_version' => $this->recommended,
            'texts' => $this->texts->getTexts($this->pages->determineLanguageId($languageId)),
        ];
    }

    private static function raise(string $default, string $override, string $envName, LoggerInterface $logger): string
    {
        if ($override === '') {
            return $default;
        }
        if (!self::isVersion($override)) {
            $logger->error('Ignoring malformed mobile app version override.', ['variable' => $envName]);
            return $default;
        }

        return self::compare($override, $default) > 0 ? $override : $default;
    }

    private static function isVersion(string $version): bool
    {
        return preg_match(self::VERSION_PATTERN, $version) === 1;
    }

    /** Compare two validated versions by SemVer precedence, with no integer size limit. */
    private static function compare(string $left, string $right): int
    {
        $leftParts = explode('-', $left, 2);
        $rightParts = explode('-', $right, 2);
        $rightCoreParts = explode('.', $rightParts[0]);
        foreach (explode('.', $leftParts[0]) as $index => $part) {
            $comparison = self::compareNumber($part, $rightCoreParts[$index]);
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        $leftPre = $leftParts[1] ?? null;
        $rightPre = $rightParts[1] ?? null;
        if ($leftPre === null || $rightPre === null) {
            return ($leftPre === null) <=> ($rightPre === null);
        }

        $rightIdentifiers = explode('.', $rightPre);
        $leftIdentifiers = explode('.', $leftPre);
        foreach ($leftIdentifiers as $index => $identifier) {
            $other = $rightIdentifiers[$index] ?? null;
            if ($other === null) {
                return 1;
            }
            $leftNumeric = ctype_digit($identifier);
            $rightNumeric = ctype_digit($other);
            $comparison = match (true) {
                $leftNumeric && $rightNumeric => self::compareNumber($identifier, $other),
                $leftNumeric !== $rightNumeric => $rightNumeric <=> $leftNumeric,
                default => strcmp($identifier, $other),
            };
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        return count($leftIdentifiers) <=> count($rightIdentifiers);
    }

    private static function compareNumber(string $left, string $right): int
    {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
