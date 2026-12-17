<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

use App\Entity\User;

/**
 * The five layers of participant activity (D321), in order. Any "no" stops
 * tracking. Impersonation is told to the caller by
 * {@see \App\Service\Auth\UserContextService::isImpersonating()}.
 */
final class ActivityPolicy
{
    public function __construct(
        private readonly ActivitySettingsService $settings,
    ) {
    }

    public function decide(?User $user, bool $impersonated): ActivityDecision
    {
        $settings = $this->settings->current();
        $choice = $settings->personalChoice;

        if ($user === null) {
            return new ActivityDecision(false, false, false, $choice, null);
        }

        $share = $this->share($user, $choice);
        $tracked = !$impersonated
            && $settings->enabled
            && ($settings->audience !== ActivitySettings::AUDIENCE_TRACKED_GROUPS || $this->inTrackedGroup($user))
            && $share;

        return new ActivityDecision(
            $tracked,
            $tracked && $settings->trackPageTime,
            $tracked && $settings->trackClicks,
            $choice,
            $share,
        );
    }

    public function pageTracked(int $pageId, ActivitySettings $settings): bool
    {
        $named = in_array($pageId, $settings->pages, true);

        return $settings->pagesMode === ActivitySettings::PAGES_ONLY_SELECTED ? $named : !$named;
    }

    private function share(User $user, string $choice): bool
    {
        $stored = $user->getActivityChoice();

        return match ($choice) {
            ActivitySettings::CHOICE_NONE => true,
            ActivitySettings::CHOICE_OPT_IN => $stored === 1,
            ActivitySettings::CHOICE_OPT_OUT => $stored !== 0,
            default => false,
        };
    }

    private function inTrackedGroup(User $user): bool
    {
        foreach ($user->getGroups() as $group) {
            if ($group->isDeleted()) {
                continue;
            }
            if ($group->isTrackActivity()) {
                return true;
            }
        }

        return false;
    }
}
