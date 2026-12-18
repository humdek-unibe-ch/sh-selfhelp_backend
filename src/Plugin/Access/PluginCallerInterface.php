<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Plugin\Access;

/**
 * Who calls a plugin endpoint and what they may do (contract C33): the
 * signed-in user, and whether they hold one of the plugin's own permissions.
 * A plugin uses it to name the actor of a write (C20) and to draw only the
 * buttons whose route will answer; the host still checks every route itself.
 * What the caller may do with one item is
 * {@see \App\Plugin\Resource\PluginResourceServiceInterface::rightsFor()}.
 */
interface PluginCallerInterface
{
    /** The signed-in user (the impersonated one during an impersonation), or null for a visitor. */
    public function userId(): ?int;

    /** The public id (UUID v4) of the signed-in user, for anything a client sees; null for a visitor. */
    public function userPublicId(): ?string;

    /** The caller's timezone: the signed-in user's, else the CMS default, else UTC (daily windows, dates shown to them). */
    public function timezone(): \DateTimeZone;

    /**
     * Whether the signed-in user holds `$permission`, one of the permissions the
     * plugin's manifest declares; the superuser holds every one. A visitor holds none.
     *
     * @throws \InvalidArgumentException a programming error: the plugin is not installed and enabled, or does not declare
     *         the permission
     */
    public function holds(string $pluginId, string $permission): bool;
}
