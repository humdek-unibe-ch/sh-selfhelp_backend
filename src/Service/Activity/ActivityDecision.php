<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\Activity;

/**
 * Whether this caller is tracked, which kinds the client may send, and the
 * personal choice that sits on top of the instance and audience layers (D321).
 */
final readonly class ActivityDecision
{
    public function __construct(
        public bool $tracked,
        public bool $pageView,
        public bool $click,
        public string $choice,
        public ?bool $share,
    ) {
    }

    /**
     * The user-data `activity` object of 3h.6.
     *
     * @return array{tracked: bool, kinds: array{page_view: bool, click: bool}, choice: string, share: bool|null}
     */
    public function toUserData(): array
    {
        return [
            'tracked' => $this->tracked,
            'kinds' => [
                'page_view' => $this->pageView,
                'click' => $this->click,
            ],
            'choice' => $this->choice,
            'share' => $this->share,
        ];
    }
}
