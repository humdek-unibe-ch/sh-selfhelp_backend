<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Tests\Unit\Service\Activity;

use App\Entity\Group;
use App\Entity\User;
use App\Entity\UsersGroup;
use App\Service\Activity\ActivityPolicy;
use App\Service\Activity\ActivitySettings;
use App\Service\Activity\ActivitySettingsService;
use App\Service\Core\PublicId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The activity decision follows every layer of D321 (P7-A1).
 */
final class ActivityPolicyTest extends TestCase
{
    /**
     * @param array{
     *     enabled?: bool,
     *     trackPageTime?: bool,
     *     trackClicks?: bool,
     *     audience?: string,
     *     personalChoice?: string,
     *     pagesMode?: string,
     *     pages?: list<int>
     * } $settings
     */
    #[DataProvider('decisionCases')]
    public function testDecision(
        array $settings,
        string $userKind,
        ?int $activityChoice,
        bool $impersonated,
        bool $tracked,
        bool $pageView,
        bool $click,
        ?bool $share,
    ): void {
        $policy = $this->policy($this->settings($settings));
        $user = $this->user($userKind, $activityChoice);
        $decision = $policy->decide($user, $impersonated);

        self::assertSame($tracked, $decision->tracked);
        self::assertSame($pageView, $decision->pageView);
        self::assertSame($click, $decision->click);
        self::assertSame($share, $decision->share);
        self::assertSame(
            $settings['personalChoice'] ?? ActivitySettings::CHOICE_OPT_IN,
            $decision->choice,
        );
    }

    /**
     * Twelve cases of P7-A1. The last one is the baseline a tracked all-users
     * participant would otherwise hit, then impersonated.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: ?int, 3: bool, 4: bool, 5: bool, 6: bool, 7: ?bool}>
     */
    public static function decisionCases(): iterable
    {
        $on = [
            'enabled' => true,
            'trackPageTime' => true,
            'trackClicks' => false,
            'audience' => ActivitySettings::AUDIENCE_ALL_USERS,
            'personalChoice' => ActivitySettings::CHOICE_NONE,
        ];

        yield 'enabled off' => [
            ['enabled' => false, 'personalChoice' => ActivitySettings::CHOICE_NONE],
            'plain',
            null,
            false,
            false,
            false,
            false,
            true,
        ];

        yield 'all users' => [
            $on,
            'plain',
            null,
            false,
            true,
            true,
            false,
            true,
        ];

        yield 'tracked groups with membership' => [
            array_merge($on, ['audience' => ActivitySettings::AUDIENCE_TRACKED_GROUPS]),
            'tracked_member',
            null,
            false,
            true,
            true,
            false,
            true,
        ];

        yield 'tracked groups without membership' => [
            array_merge($on, ['audience' => ActivitySettings::AUDIENCE_TRACKED_GROUPS]),
            'untracked_member',
            null,
            false,
            false,
            false,
            false,
            true,
        ];

        yield 'choice none' => [
            $on,
            'plain',
            0,
            false,
            true,
            true,
            false,
            true,
        ];

        yield 'opt_in unchosen' => [
            array_merge($on, ['personalChoice' => ActivitySettings::CHOICE_OPT_IN]),
            'plain',
            null,
            false,
            false,
            false,
            false,
            false,
        ];

        yield 'opt_in chosen' => [
            array_merge($on, ['personalChoice' => ActivitySettings::CHOICE_OPT_IN]),
            'plain',
            1,
            false,
            true,
            true,
            false,
            true,
        ];

        yield 'opt_out unchosen' => [
            array_merge($on, ['personalChoice' => ActivitySettings::CHOICE_OPT_OUT]),
            'plain',
            null,
            false,
            true,
            true,
            false,
            true,
        ];

        yield 'opt_out refused' => [
            array_merge($on, ['personalChoice' => ActivitySettings::CHOICE_OPT_OUT]),
            'plain',
            0,
            false,
            false,
            false,
            false,
            false,
        ];

        yield 'guest' => [
            $on,
            'guest',
            null,
            false,
            false,
            false,
            false,
            null,
        ];

        yield 'impersonated' => [
            $on,
            'plain',
            null,
            true,
            false,
            false,
            false,
            true,
        ];

        yield 'clicks on when tracked' => [
            array_merge($on, ['trackClicks' => true]),
            'plain',
            null,
            false,
            true,
            true,
            true,
            true,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function settings(array $overrides): ActivitySettings
    {
        $defaults = ActivitySettings::defaults();

        $pages = $defaults->pages;
        if (isset($overrides['pages']) && is_array($overrides['pages'])) {
            $ids = [];
            foreach ($overrides['pages'] as $id) {
                if (is_int($id)) {
                    $ids[] = $id;
                }
            }
            $pages = $ids;
        }
        $retention = $overrides['retentionDays'] ?? $defaults->retentionDays;

        return new ActivitySettings(
            (bool) ($overrides['enabled'] ?? $defaults->enabled),
            (bool) ($overrides['trackPageTime'] ?? $defaults->trackPageTime),
            (bool) ($overrides['trackClicks'] ?? $defaults->trackClicks),
            is_string($overrides['audience'] ?? null) ? $overrides['audience'] : $defaults->audience,
            is_string($overrides['personalChoice'] ?? null) ? $overrides['personalChoice'] : $defaults->personalChoice,
            is_string($overrides['pagesMode'] ?? null) ? $overrides['pagesMode'] : $defaults->pagesMode,
            $pages,
            is_numeric($retention) ? (int) $retention : $defaults->retentionDays,
        );
    }

    private function policy(ActivitySettings $settings): ActivityPolicy
    {
        $service = $this->createStub(ActivitySettingsService::class);
        $service->method('current')->willReturn($settings);

        return new ActivityPolicy($service);
    }

    private function user(string $kind, ?int $activityChoice): ?User
    {
        if ($kind === 'guest') {
            return null;
        }

        $user = new User(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'), PublicId::generate());
        $user->setActivityChoice($activityChoice);

        if ($kind === 'tracked_member' || $kind === 'untracked_member') {
            $group = new Group();
            $group->setName('qa_activity');
            $group->setDescription('qa');
            $group->setTrackActivity($kind === 'tracked_member');
            $membership = new UsersGroup();
            $membership->setGroup($group);
            $user->addUsersGroup($membership);
        }

        return $user;
    }
}
