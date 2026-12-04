<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Entity;

/**
 * Closed set of page-type kinds (F35). One fact on `page_types.kind`; payloads
 * expose the derived booleans `is_system` and `is_settings`.
 */
enum PageKind: string
{
    /** Every page an editor creates, CMS app pages included. */
    case Content = 'content';

    /** Platform pages (login, home, impressum, …): never deleted, published after migrations. */
    case System = 'system';

    /** Settings stores: never deleted, read live without publish, configuration in the admin. */
    case Settings = 'settings';
}
