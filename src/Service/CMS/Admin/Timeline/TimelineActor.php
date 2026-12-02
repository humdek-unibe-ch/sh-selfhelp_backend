<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin\Timeline;

use App\Service\Revision\ActorKind;

/**
 * Who did it, as a line of the participant timeline states it (contract C7): the person for the kinds `user` and
 * `on_behalf`, a fixed word for the others, so a job, a visitor or the platform never shows a person.
 */
final class TimelineActor
{
    /**
     * @return array{user_id: int|null, label: string|null, kind: string}
     */
    public static function of(string $kind, ?int $userId, ?string $label): array
    {
        $actor = ActorKind::tryFrom($kind) ?? ActorKind::System;

        return match ($actor) {
            ActorKind::User, ActorKind::OnBehalf => ['user_id' => $userId, 'label' => $label, 'kind' => $actor->value],
            ActorKind::Job => ['user_id' => null, 'label' => 'Scheduled job', 'kind' => $actor->value],
            ActorKind::Visitor => ['user_id' => null, 'label' => 'Visitor', 'kind' => $actor->value],
            ActorKind::System => ['user_id' => null, 'label' => 'System', 'kind' => $actor->value],
        };
    }

    /** @return array{user_id: int|null, label: string|null, kind: string} */
    public static function system(): array
    {
        return self::of(ActorKind::System->value, null, null);
    }

    /** @return array{user_id: int|null, label: string|null, kind: string} */
    public static function job(): array
    {
        return self::of(ActorKind::Job->value, null, null);
    }

    /**
     * The person behind a change of a job that was logged with a user (an administrator), or the platform when nobody was
     * signed in.
     *
     * @return array{user_id: int|null, label: string|null, kind: string}
     */
    public static function personOrSystem(?int $userId, ?string $label): array
    {
        return $userId === null
            ? self::system()
            : self::of(ActorKind::User->value, $userId, $label);
    }
}
